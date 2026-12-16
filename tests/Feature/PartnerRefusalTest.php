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

it('refuses to record a success whose body is not a JSON document', function (string $body) {
    $e = sendThroughPeppolAnswering(200, $body);

    expect($e)->toBeInstanceOf(UnreadableResponse::class)
        ->toBeInstanceOf(NetworkException::class)
        ->and($e->status)->toBe(200)
        ->and($e->body)->toBe($body)
        ->and($e->getMessage())->toContain('before sending it again');
})->with(['empty' => '', 'html' => '<html><body>Service temporarily unavailable</body></html>', 'scalar' => '"ok"']);
