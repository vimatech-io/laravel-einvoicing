<?php

declare(strict_types=1);

use Vimatech\EInvoicing\EInvoiceManager;
use Vimatech\EInvoicing\Enums\Format;
use Vimatech\EInvoicing\Exceptions\EInvoicingException;
use Vimatech\EInvoicing\Routing\EInvoiceRouter;
use Vimatech\EInvoicing\Tests\Support\InvoiceFactory;

it('refuses a default format that is not a Format value', function (string $format) {
    config()->set('einvoicing.default_format', $format);

    expect(fn () => app(EInvoiceManager::class))
        ->toThrow(EInvoicingException::class, "is \"{$format}\", which is not one of ubl, cii, facturx");
})->with(['CII', 'xrechnung', '']);

it('generates in the configured default format', function () {
    config()->set('einvoicing.default_format', 'cii');

    expect(app(EInvoiceManager::class)->generate(InvoiceFactory::standardInvoice())->format)->toBe(Format::Cii);
});

it('refuses a routing entry that does not name a network', function (mixed $network) {
    config()->set('einvoicing.routing', ['FR' => $network]);

    expect(fn () => app(EInvoiceRouter::class))->toThrow(EInvoicingException::class, 'einvoicing.routing.FR');
})->with([[['fr_pdp']], 1, true]);

it('treats a null routing entry as no route for that country', function () {
    config()->set('einvoicing.routing', ['FR' => null, 'BE' => 'peppol']);
    config()->set('einvoicing.fallback', null);

    $router = app(EInvoiceRouter::class);

    expect($router->supports('FR'))->toBeFalse()
        ->and($router->supports('BE'))->toBeTrue();
});

it('refuses a fallback that does not name a network', function (mixed $fallback) {
    config()->set('einvoicing.fallback', $fallback);

    expect(fn () => app(EInvoiceRouter::class))->toThrow(EInvoicingException::class, 'einvoicing.fallback');
})->with([[['peppol']], 1, false]);
