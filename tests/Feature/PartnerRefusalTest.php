<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Vimatech\EInvoicing\Enums\LifecycleStatus;
use Vimatech\EInvoicing\Events\EInvoiceDelivered;
use Vimatech\EInvoicing\Events\EInvoiceDispatched;
use Vimatech\EInvoicing\Events\EInvoiceRejected;
use Vimatech\EInvoicing\Exceptions\NetworkException;
use Vimatech\EInvoicing\Exceptions\RequestRefused;
use Vimatech\EInvoicing\Exceptions\UnreadableResponse;
use Vimatech\EInvoicing\Facades\EInvoice;
use Vimatech\EInvoicing\Formats\UblGenerator;
use Vimatech\EInvoicing\Networks\FrPdpDriver;
use Vimatech\EInvoicing\Networks\PeppolDriver;
use Vimatech\EInvoicing\Tests\Support\InvoiceFactory;

function sendThroughPeppolAnswering(int $status, array|string $body): Throwable
{
    $http = new HttpFactory;
    $http->fake(['*/documents' => $http->response($body, $status)]);
    $driver = new PeppolDriver($http, ['base_url' => 'https://ap.example.test', 'token' => 't'], 'peppol');
    $invoice = InvoiceFactory::standardInvoice();

    try {
        $driver->send((new UblGenerator)->generate($invoice), $invoice);
    } catch (Throwable $e) {
        return $e;
    }

    throw new LogicException('The driver did not throw.');
}

it('raises a refusal, still a NetworkException, when the partner answers 400 or 422', function (int $status) {
    $e = sendThroughPeppolAnswering($status, ['status' => 'rejected', 'reason' => 'BR-CO-10']);

    expect($e)->toBeInstanceOf(RequestRefused::class)
        ->toBeInstanceOf(NetworkException::class)
        ->and($e->status)->toBe($status)
        ->and($e->reason)->toBe('BR-CO-10')
        ->and($e->payload)->toBe(['status' => 'rejected', 'reason' => 'BR-CO-10'])
        ->and($e->getMessage())->toContain('BR-CO-10');
})->with([400, 422]);

it('treats any status other than 400 and 422 as a transport failure', function (int $status) {
    expect(sendThroughPeppolAnswering($status, ['error' => 'busy']))
        ->toBeInstanceOf(NetworkException::class)
        ->not->toBeInstanceOf(RequestRefused::class);
})->with([401, 408, 429, 500, 503]);

it('reads the reason a French PDP gives under its own key', function () {
    $http = new HttpFactory;
    $http->fake(['*/invoices' => $http->response(['statut' => 'rejete', 'motif' => 'SIRET inconnu'], 422)]);
    $driver = new FrPdpDriver($http, ['base_url' => 'https://pdp.example.test', 'token' => 't'], 'fr_pdp');
    $invoice = InvoiceFactory::standardInvoice();

    expect(fn () => $driver->send((new UblGenerator)->generate($invoice), $invoice))
        ->toThrow(RequestRefused::class, 'SIRET inconnu');
});

it('announces a refused dispatch as a rejection before rethrowing it', function () {
    config()->set('einvoicing.networks.peppol.base_url', 'https://ap.example.test');
    config()->set('einvoicing.networks.peppol.token', 't');
    Http::fake(['*' => Http::response(['status' => 'rejected', 'reason' => 'BR-CO-10'], 422)]);
    Event::fake([EInvoiceDispatched::class, EInvoiceDelivered::class, EInvoiceRejected::class]);

    expect(fn () => EInvoice::send(InvoiceFactory::standardInvoice(), networkKey: 'peppol'))
        ->toThrow(RequestRefused::class);

    Event::assertDispatched(EInvoiceDispatched::class);
    Event::assertNotDispatched(EInvoiceDelivered::class);
    Event::assertDispatched(EInvoiceRejected::class, fn (EInvoiceRejected $event) => $event->result->status === LifecycleStatus::Rejected
        && $event->result->network === 'peppol'
        && $event->result->reason === 'BR-CO-10'
        && $event->invoice?->number === 'INV-2024-0001');
});

it('announces no rejection for a transport failure', function () {
    config()->set('einvoicing.networks.peppol.base_url', 'https://ap.example.test');
    config()->set('einvoicing.networks.peppol.token', 't');
    Http::fake(['*' => Http::response(['error' => 'down'], 503)]);
    Event::fake([EInvoiceRejected::class]);

    expect(fn () => EInvoice::send(InvoiceFactory::standardInvoice(), networkKey: 'peppol'))
        ->toThrow(NetworkException::class);

    Event::assertNotDispatched(EInvoiceRejected::class);
});

it('refuses to record a submission whose body is not a JSON object', function (string $body) {
    $e = sendThroughPeppolAnswering(200, $body);

    expect($e)->toBeInstanceOf(UnreadableResponse::class)
        ->toBeInstanceOf(NetworkException::class)
        ->and($e->status)->toBe(200)
        ->and($e->body)->toBe($body)
        ->and($e->getMessage())->toContain('do not send it again');
})->with(['html' => '<html><body>Service temporarily unavailable</body></html>', 'scalar' => '"ok"', 'list' => '["ok"]']);

it('records a submission answered with an empty body as submitted', function (int $status) {
    $http = new HttpFactory;
    $http->fake(['*/documents' => $http->response('', $status)]);
    $driver = new PeppolDriver($http, ['base_url' => 'https://ap.example.test', 'token' => 't'], 'peppol');
    $invoice = InvoiceFactory::standardInvoice();

    $result = $driver->send((new UblGenerator)->generate($invoice), $invoice);

    expect($result->status)->toBe(LifecycleStatus::Submitted)
        ->and($result->messageId)->toBeNull();
})->with([200, 202, 204]);

it('reads an empty inbox or an empty status answer as nothing to report', function (int $status) {
    $http = new HttpFactory;
    $http->fake(['*/inbound' => $http->response('', $status), '*/status' => $http->response('', $status)]);
    $driver = new PeppolDriver($http, ['base_url' => 'https://ap.example.test', 'token' => 't'], 'peppol');

    expect($driver->receive())->toBe([])
        ->and($driver->fetchStatus('msg-1')->status)->toBe(LifecycleStatus::Unknown);
})->with([200, 204]);

it('refuses a read whose body is not JSON without advising a resend', function () {
    $http = new HttpFactory;
    $http->fake(['*' => $http->response('<html>maintenance</html>', 200)]);
    $driver = new PeppolDriver($http, ['base_url' => 'https://ap.example.test', 'token' => 't'], 'peppol');

    foreach ([fn () => $driver->receive(), fn () => $driver->fetchStatus('msg-1')] as $read) {
        try {
            $read();
            throw new LogicException('The driver did not throw.');
        } catch (UnreadableResponse $e) {
            expect($e->getMessage())->toContain('could not be read')->not->toContain('send');
        }
    }
});

it('still throws the refusal when a listener of its announcement fails', function () {
    config()->set('einvoicing.networks.peppol.base_url', 'https://ap.example.test');
    config()->set('einvoicing.networks.peppol.token', 't');
    Http::fake(['*' => Http::response(['status' => 'rejected', 'reason' => 'BR-CO-10'], 422)]);
    Event::listen(EInvoiceRejected::class, fn () => throw new RuntimeException('listener failed'));

    try {
        EInvoice::send(InvoiceFactory::standardInvoice(), networkKey: 'peppol');
        throw new LogicException('send() did not throw.');
    } catch (RequestRefused $e) {
        $chain = [];
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $chain[] = $cause->getMessage();
        }

        expect($e->reason)->toBe('BR-CO-10')
            ->and($chain)->toContain('listener failed');
    }
});
