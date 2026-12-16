<?php

declare(strict_types=1);

use Vimatech\EInvoicing\Dtos\CanonicalInvoice;
use Vimatech\EInvoicing\Dtos\LineItem;
use Vimatech\EInvoicing\Dtos\Party;
use Vimatech\EInvoicing\Dtos\PrecedingInvoiceReference;
use Vimatech\EInvoicing\Dtos\TaxBreakdown;
use Vimatech\EInvoicing\Enums\ValidationProfile;
use Vimatech\EInvoicing\Exceptions\InvalidInvoice;
use Vimatech\EInvoicing\Formats\CiiGenerator;
use Vimatech\EInvoicing\Formats\Support\InvoiceValidator;
use Vimatech\EInvoicing\Formats\UblGenerator;
use Vimatech\EInvoicing\Tests\Support\InvoiceFactory;

function invoiceWith(array $overrides): CanonicalInvoice
{
    $base = InvoiceFactory::standardInvoice();

    return new CanonicalInvoice(
        number: $overrides['number'] ?? $base->number,
        issueDate: $base->issueDate,
        currency: $overrides['currency'] ?? $base->currency,
        seller: $overrides['seller'] ?? $base->seller,
        buyer: $overrides['buyer'] ?? $base->buyer,
        lines: $overrides['lines'] ?? $base->lines,
        taxBreakdowns: $overrides['taxBreakdowns'] ?? $base->taxBreakdowns,
        buyerReference: array_key_exists('buyerReference', $overrides) ? $overrides['buyerReference'] : $base->buyerReference,
        orderReference: array_key_exists('orderReference', $overrides) ? $overrides['orderReference'] : null,
        precedingInvoiceReference: $overrides['precedingInvoiceReference'] ?? null,
    );
}

it('accepts a complete invoice', function () {
    InvoiceValidator::assert(InvoiceFactory::standardInvoice());
})->throwsNoExceptions();

it('rejects a missing invoice number', function () {
    expect(fn () => InvoiceValidator::assert(invoiceWith(['number' => ' '])))
        ->toThrow(InvalidInvoice::class);
});

it('collects every violation rather than failing on the first', function () {
    $invoice = invoiceWith([
        'number' => '',
        'currency' => 'EURO',
        'buyerReference' => null,
        'orderReference' => null,
    ]);

    $violations = (new InvoiceValidator)->violations($invoice);

    expect($violations)->toHaveCount(2)
        ->and(implode(' ', $violations))->toContain('BT-1')
        ->and(implode(' ', $violations))->toContain('BT-5');
});

it('accepts an invoice carrying neither a buyer nor a purchase order reference', function () {
    $invoice = invoiceWith(['buyerReference' => null, 'orderReference' => null]);

    InvoiceValidator::assertConformsTo($invoice);

    expect((new CiiGenerator)->generate($invoice)->contents)->not->toContain('BuyerReference');
});

it('requires a buyer or purchase order reference under Peppol BIS only', function () {
    $invoice = invoiceWith(['buyerReference' => null, 'orderReference' => null]);

    expect(fn () => InvoiceValidator::assertConformsTo($invoice, ValidationProfile::PeppolBis))
        ->toThrow(InvalidInvoice::class, 'PEPPOL-EN16931-R003')
        ->and(fn () => (new UblGenerator)->generate($invoice))
        ->toThrow(InvalidInvoice::class, 'PEPPOL-EN16931-R003');
});

it('accepts a purchase order reference alone under Peppol BIS', function () {
    InvoiceValidator::assertConformsTo(
        invoiceWith(['buyerReference' => null, 'orderReference' => 'PO-1']),
        ValidationProfile::PeppolBis,
    );
})->throwsNoExceptions();

it('keeps the deprecated boolean selecting the Peppol BIS profile', function () {
    $invoice = invoiceWith(['buyerReference' => null, 'orderReference' => null]);

    expect((new InvoiceValidator)->collect($invoice))->toBeEmpty()
        ->and(implode(' ', (new InvoiceValidator)->collect($invoice, requireElectronicAddress: true)))
        ->toContain('PEPPOL-EN16931-R003');
});

it('requires a seller VAT id for standard-rated VAT', function () {
    $seller = new Party(name: 'No VAT Ltd', countryCode: 'BE', endpointId: '1', endpointScheme: '0208');

    $violations = (new InvoiceValidator)->collect(invoiceWith(['seller' => $seller]));

    expect(implode(' ', $violations))->toContain('BR-S-02');
});

it('detects an inconsistent line net amount', function () {
    $lines = [new LineItem(
        id: '1',
        name: 'Item',
        quantity: 2.0,
        netPrice: 10.0,
        lineExtensionAmount: 999.0,
        taxCategory: 'S',
        taxPercent: 21.0,
    )];

    $violations = (new InvoiceValidator)->collect(invoiceWith([
        'lines' => $lines,
        'taxBreakdowns' => [new TaxBreakdown('S', 21.0, 999.0, 209.79)],
    ]));

    expect(implode(' ', $violations))->toContain('BT-131');
});

it('detects a VAT amount that does not match the rate', function () {
    $violations = (new InvoiceValidator)->collect(invoiceWith([
        'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, 'S', 21.0)],
        'taxBreakdowns' => [new TaxBreakdown('S', 21.0, 100.0, 50.0)],
    ]));

    expect(implode(' ', $violations))->toContain('BR-CO-17');
});

it('requires an exemption reason for exempt VAT', function () {
    $violations = (new InvoiceValidator)->collect(invoiceWith([
        'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, 'E', 0.0)],
        'taxBreakdowns' => [new TaxBreakdown('E', 0.0, 100.0, 0.0)],
    ]));

    expect(implode(' ', $violations))->toContain('exemption reason');
});

it('requires electronic addresses when generating UBL for Peppol', function () {
    $seller = new Party(name: 'Seller', countryCode: 'BE', vatId: 'BE0123456789');
    $buyer = new Party(name: 'Buyer', countryCode: 'BE');

    expect(fn () => (new UblGenerator)->generate(invoiceWith(['seller' => $seller, 'buyer' => $buyer])))
        ->toThrow(InvalidInvoice::class, 'electronic address');
});

it('exposes violations on the exception', function () {
    try {
        InvoiceValidator::assert(invoiceWith(['number' => '']));
        $this->fail('expected InvalidInvoice');
    } catch (InvalidInvoice $e) {
        expect($e->violations())->not->toBeEmpty();
    }
});

it('rejects a preceding invoice reference with a blank number', function () {
    $invoice = invoiceWith(['precedingInvoiceReference' => new PrecedingInvoiceReference(' ')]);

    expect((new InvoiceValidator)->collect($invoice))
        ->toContain('BR-55 (BT-25): a preceding invoice reference must carry the number of the referenced invoice');
});

it('accepts a preceding invoice reference without an issue date', function () {
    InvoiceValidator::assert(invoiceWith([
        'precedingInvoiceReference' => new PrecedingInvoiceReference('INV-2024-0001'),
    ]));
})->throwsNoExceptions();

it('does not require a preceding invoice reference on a credit note', function () {
    InvoiceValidator::assert(InvoiceFactory::creditNote());
})->throwsNoExceptions();

it('rejects a line whose VAT rate has no breakdown at that rate (BR-S-08)', function () {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, 'S', 20.0)],
        'taxBreakdowns' => [new TaxBreakdown('S', 10.0, 100.0, 10.0)],
    ]));

    expect(implode(' ', $violations))->toContain('BR-S-08')
        ->and(implode(' ', $violations))->toContain('S at 20%');
});

it('rejects a line whose VAT category has no breakdown at all (BR-Z-01)', function () {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, 'Z', 0.0)],
        'taxBreakdowns' => [new TaxBreakdown('S', 20.0, 100.0, 20.0)],
    ]));

    expect(implode(' ', $violations))->toContain('BR-Z-01')
        ->and(implode(' ', $violations))->toContain('BR-S-08');
});

it('rejects breakdowns whose taxable amounts are swapped between rates', function () {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'lines' => [
            new LineItem('1', 'Book', 1.0, 100.0, 100.0, 'S', 5.5),
            new LineItem('2', 'Laptop', 1.0, 200.0, 200.0, 'S', 20.0),
        ],
        'taxBreakdowns' => [
            new TaxBreakdown('S', 5.5, 200.0, 11.0),
            new TaxBreakdown('S', 20.0, 100.0, 20.0),
        ],
    ]));

    expect(array_values(array_filter($violations, fn (string $v) => str_contains($v, 'BR-S-08'))))->toHaveCount(2);
});

it('rejects a non-zero rate on a line of a zero-rated category (BR-Z-05)', function () {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, 'Z', 5.0)],
        'taxBreakdowns' => [new TaxBreakdown('Z', 0.0, 100.0, 0.0)],
    ]));

    expect(implode(' ', $violations))->toContain('BR-Z-05');
});

it('accepts lines at several rates each matched by its breakdown', function () {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'lines' => [
            new LineItem('1', 'Book', 1.0, 100.0, 100.0, 'S', 5.5),
            new LineItem('2', 'Laptop', 1.0, 200.0, 200.0, 'S', 20.0),
            new LineItem('3', 'Export', 1.0, 50.0, 50.0, 'Z', 0.0),
        ],
        'taxBreakdowns' => [
            new TaxBreakdown('S', 20.0, 200.0, 40.0),
            new TaxBreakdown('S', 5.5, 100.0, 5.5),
            new TaxBreakdown('Z', 0.0, 50.0, 0.0),
        ],
    ]));

    expect($violations)->toBe([]);
});

function violationsMatching(array $violations, string $needle): array
{
    return array_values(array_filter($violations, fn (string $v) => str_contains($v, $needle)));
}

it('reports a breakdown declared at the wrong rate once', function () {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, 'S', 20.0)],
        'taxBreakdowns' => [new TaxBreakdown('S', 10.0, 100.0, 10.0)],
    ]));

    expect(violationsMatching($violations, 'BR-S-08'))->toHaveCount(1);
});

it('reports a missing VAT breakdown once, as BG-23', function () {
    $violations = (new InvoiceValidator)->violations(invoiceWith(['taxBreakdowns' => []]));

    expect(violationsMatching($violations, 'BG-23'))->toHaveCount(1)
        ->and(violationsMatching($violations, 'BR-S-01'))->toBe([]);
});

it('reports a non-zero rate on a zero-rated line once', function () {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, 'Z', 5.0)],
        'taxBreakdowns' => [new TaxBreakdown('Z', 0.0, 100.0, 0.0)],
    ]));

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toContain('BR-Z-05');
});

it('says a line not subject to VAT carries no rate rather than a zero one (BR-O-05)', function () {
    $base = InvoiceFactory::outOfScopeInvoice();
    $invoice = new CanonicalInvoice(...array_merge(get_object_vars($base), [
        'lines' => [new LineItem('1', 'Disbursement', 1.0, 100.0, 100.0, 'O', 5.0)],
    ]));

    $violations = violationsMatching((new InvoiceValidator)->violations($invoice), 'BR-O-05');

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toContain('carries no VAT rate')
        ->and($violations[0])->not->toContain('requires a zero VAT rate');
});

it('does not cite a line rule for the rate of a VAT breakdown', function () {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, 'S', 0.0)],
        'taxBreakdowns' => [new TaxBreakdown('S', 0.0, 100.0, 0.0)],
    ]));

    expect(violationsMatching($violations, 'BR-S-05'))->toBe([])
        ->and(violationsMatching($violations, '(BT-119)'))->toHaveCount(1);
});
