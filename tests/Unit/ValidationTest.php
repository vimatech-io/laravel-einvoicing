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
    $base = get_object_vars(InvoiceFactory::standardInvoice());

    return new CanonicalInvoice(...array_merge($base, ['orderReference' => null], $overrides));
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

function partyWith(Party $party, array $overrides): Party
{
    return new Party(...array_merge(get_object_vars($party), $overrides));
}

it('refuses a breakdown taxable amount one cent away from the sum of its lines (BR-S-08)', function () {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'taxBreakdowns' => [new TaxBreakdown('S', 21.0, 1250.01, 262.5)],
    ]));

    expect(violationsMatching($violations, 'BR-S-08'))->toHaveCount(1);
});

it('reports a breakdown of a category that no line carries', function () {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'taxBreakdowns' => [new TaxBreakdown('S', 21.0, 1250.0, 262.5), new TaxBreakdown('Z', 0.0, 0.0, 0.0)],
    ]));

    expect($violations)->toBe(['BG-23: the VAT breakdown declares category Z, which no line carries']);
});

it('names the exemption rule of each category', function (string $category, string $rule) {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'seller' => partyWith(InvoiceFactory::seller(), ['vatId' => $category === 'O' ? null : 'BE0123456789']),
        'buyer' => partyWith(InvoiceFactory::buyer(), ['vatId' => $category === 'O' ? null : 'BE9876543210']),
        'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, $category, 0.0)],
        'taxBreakdowns' => [new TaxBreakdown($category, 0.0, 100.0, 0.0)],
    ]));

    expect(violationsMatching($violations, "({$rule}): an exemption reason"))->toHaveCount(1);
})->with([['E', 'BR-E-10'], ['AE', 'BR-AE-10'], ['K', 'BR-IC-10'], ['G', 'BR-G-10'], ['O', 'BR-O-10']]);

it('names the rules of categories K, L and M by their EN 16931 prefix', function (string $category, string $rule) {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, 'S', 21.0), new LineItem('2', 'Item', 1.0, 50.0, 50.0, $category, 0.0)],
        'taxBreakdowns' => [new TaxBreakdown('S', 21.0, 100.0, 21.0)],
    ]));

    expect(violationsMatching($violations, $rule))->toHaveCount(1);
})->with([['K', 'BR-IC-01'], ['L', 'BR-IG-01'], ['M', 'BR-IP-01']]);

it('refuses a VAT category code outside UNCL5305 (BR-CL-17, BR-CL-18)', function () {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, 'X', 21.0)],
        'taxBreakdowns' => [new TaxBreakdown('X', 21.0, 100.0, 21.0)],
    ]));

    expect(violationsMatching($violations, 'BR-CL-18'))->toHaveCount(1)
        ->and(violationsMatching($violations, 'BR-CL-17'))->toHaveCount(1);
});

it('accepts the split payment category B', function () {
    expect((new InvoiceValidator)->violations(invoiceWith([
        'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, 'B', 22.0)],
        'taxBreakdowns' => [new TaxBreakdown('B', 22.0, 100.0, 22.0)],
    ])))->toBe([]);
});

it('requires a buyer VAT identifier or legal registration identifier for reverse charge (BR-AE-02)', function () {
    $reverseCharge = fn (Party $buyer) => invoiceWith([
        'buyer' => $buyer,
        'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, 'AE', 0.0)],
        'taxBreakdowns' => [new TaxBreakdown('AE', 0.0, 100.0, 0.0, 'Reverse charge')],
    ]);

    expect(violationsMatching((new InvoiceValidator)->violations($reverseCharge(partyWith(InvoiceFactory::buyer(), ['vatId' => null, 'legalRegistrationId' => null]))), 'BR-AE-02'))->toHaveCount(1)
        ->and((new InvoiceValidator)->violations($reverseCharge(partyWith(InvoiceFactory::buyer(), ['vatId' => null]))))->toBe([]);
});

it('refuses a VAT identifier on an invoice not subject to VAT (BR-O-02)', function () {
    $base = InvoiceFactory::outOfScopeInvoice();
    $invoice = new CanonicalInvoice(...array_merge(get_object_vars($base), ['seller' => InvoiceFactory::seller()]));

    expect(violationsMatching((new InvoiceValidator)->violations($invoice), 'BR-O-02'))->toHaveCount(1);
});

it('refuses another VAT category next to one not subject to VAT, once (BR-O-11)', function () {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, 'S', 21.0), new LineItem('2', 'Item', 1.0, 50.0, 50.0, 'O', 0.0)],
        'taxBreakdowns' => [new TaxBreakdown('S', 21.0, 100.0, 21.0), new TaxBreakdown('O', 0.0, 50.0, 0.0, 'Not subject to VAT')],
    ]));

    expect(violationsMatching($violations, 'BR-O-1'))->toHaveCount(1);
});

it('refuses a negative item net price (BR-27)', function () {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'lines' => [new LineItem('1', 'Item', 3.0, 100.0, 300.0, 'S', 21.0), new LineItem('2', 'Discount', 2.0, -50.0, -100.0, 'S', 21.0)],
        'taxBreakdowns' => [new TaxBreakdown('S', 21.0, 200.0, 42.0)],
    ]));

    expect(violationsMatching($violations, 'BR-27'))->toHaveCount(1);
});

it('refuses a negative paid amount (BT-113)', function () {
    expect(violationsMatching((new InvoiceValidator)->violations(invoiceWith(['prepaidAmount' => -50.0])), 'BT-113'))->toHaveCount(1);
});

it('reports a number that is not finite instead of failing in the generator', function (array $overrides, string $field) {
    $invoice = invoiceWith($overrides);

    expect(violationsMatching((new InvoiceValidator)->violations($invoice), $field))->toHaveCount(1)
        ->and(fn () => (new UblGenerator)->generate($invoice))->toThrow(InvalidInvoice::class, 'not a finite number');
})->with([
    'net price' => [['lines' => [new LineItem('1', 'Item', 1.0, NAN, 100.0, 'S', 21.0)]], 'lines[0].netPrice'],
    'quantity' => [['lines' => [new LineItem('1', 'Item', NAN, 100.0, 100.0, 'S', 21.0)]], 'lines[0].quantity'],
    'tax amount' => [['taxBreakdowns' => [new TaxBreakdown('S', 21.0, 1250.0, NAN)]], 'taxBreakdowns[0].taxAmount'],
    'paid amount' => [['prepaidAmount' => INF], 'prepaidAmount'],
]);

it('refuses text that XML 1.0 cannot carry, naming the field', function (array $overrides, string $field) {
    $invoice = invoiceWith($overrides);

    expect(violationsMatching((new InvoiceValidator)->violations($invoice), $field))->toHaveCount(1)
        ->and(fn () => (new CiiGenerator)->generate($invoice))->toThrow(InvalidInvoice::class, $field);
})->with([
    'control character' => [['note' => "line1\x01end"], 'note'],
    'invalid UTF-8' => [['seller' => partyWith(InvoiceFactory::seller(), ['name' => "bad \xC3\x28 byte"])], 'seller.name'],
]);

it('accepts tabs and line breaks in text', function () {
    expect((new InvoiceValidator)->violations(invoiceWith(['note' => "a\r\nb\tc"])))->toBe([]);
});

it('treats a blank optional value as absent', function () {
    $blankEndpoint = partyWith(InvoiceFactory::buyer(), ['endpointId' => '', 'endpointScheme' => ' ']);

    expect($blankEndpoint->hasElectronicAddress())->toBeFalse()
        ->and(violationsMatching((new InvoiceValidator)->violations(invoiceWith(['buyer' => $blankEndpoint]), ValidationProfile::PeppolBis), 'electronic address'))->toHaveCount(1)
        ->and(violationsMatching((new InvoiceValidator)->violations(invoiceWith(['buyerReference' => ' ', 'orderReference' => '']), ValidationProfile::PeppolBis), 'PEPPOL-EN16931-R003'))->toHaveCount(1)
        ->and(violationsMatching((new InvoiceValidator)->violations(invoiceWith([
            'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, 'E', 0.0)],
            'taxBreakdowns' => [new TaxBreakdown('E', 0.0, 100.0, 0.0, exemptionReason: '')],
        ])), 'BR-E-10'))->toHaveCount(1);
});

it('never inspects the metadata, which no document renders', function () {
    $cycle = new stdClass;
    $cycle->children = [$cycle];

    $invoice = invoiceWith(['metadata' => [
        'rate' => NAN,
        'digest' => "\xC3\x28\x00",
        'graph' => $cycle,
        'tenant' => (object) ['balance' => INF, 'note' => "\x01"],
        'draft' => new LineItem('9', "bad \x01", NAN, NAN, NAN, 'X', NAN),
    ]]);

    expect((new InvoiceValidator)->violations($invoice))->toBe([]);
});

it('keeps reporting the checks that need no arithmetic when a number is not finite', function () {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'lines' => [new LineItem('1', ' ', 1.0, NAN, 100.0, 'S', 21.0)],
    ]));

    expect(violationsMatching($violations, 'lines[0].netPrice'))->toHaveCount(1)
        ->and(violationsMatching($violations, 'BT-153'))->toHaveCount(1)
        ->and(violationsMatching($violations, 'BT-131'))->toBe([]);
});

it('cites BR-x-08 for an undeclared breakdown only when it carries a taxable amount', function () {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'taxBreakdowns' => [new TaxBreakdown('S', 21.0, 1250.0, 262.5), new TaxBreakdown('Z', 0.0, 50.0, 0.0)],
    ]));

    expect($violations)->toBe(['BR-Z-08: the VAT breakdown declares category Z, which no line carries']);
});

it('requires a VAT amount of exactly zero in a category that carries no VAT', function (string $category, string $rule) {
    $violations = (new InvoiceValidator)->violations(invoiceWith([
        'seller' => partyWith(InvoiceFactory::seller(), ['vatId' => $category === 'O' ? null : 'BE0123456789']),
        'buyer' => partyWith(InvoiceFactory::buyer(), ['vatId' => $category === 'O' ? null : 'BE9876543210']),
        'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, $category, 0.0)],
        'taxBreakdowns' => [new TaxBreakdown($category, 0.0, 100.0, 0.02, 'Reason')],
    ]));

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toContain("({$rule})");
})->with([['Z', 'BR-Z-09'], ['E', 'BR-E-09'], ['AE', 'BR-AE-09'], ['K', 'BR-IC-09'], ['G', 'BR-G-09'], ['O', 'BR-O-09']]);

it('groups a rate of negative zero with zero', function () {
    expect((new InvoiceValidator)->violations(invoiceWith([
        'lines' => [new LineItem('1', 'Item', 1.0, 100.0, 100.0, 'L', -0.0)],
        'taxBreakdowns' => [new TaxBreakdown('L', 0.0, 100.0, 0.0)],
    ])))->toBe([]);
});
