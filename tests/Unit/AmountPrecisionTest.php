<?php

declare(strict_types=1);

use Vimatech\EInvoicing\Dtos\CanonicalInvoice;
use Vimatech\EInvoicing\Dtos\LineItem;
use Vimatech\EInvoicing\Dtos\TaxBreakdown;
use Vimatech\EInvoicing\Exceptions\InvalidInvoice;
use Vimatech\EInvoicing\Formats\CiiGenerator;
use Vimatech\EInvoicing\Formats\Support\Decimal;
use Vimatech\EInvoicing\Formats\Support\InvoiceValidator;
use Vimatech\EInvoicing\Formats\UblGenerator;
use Vimatech\EInvoicing\Tests\Support\InvoiceFactory;

/**
 * @param  list<array{float, float, float}>  $lines  quantity, unit price, net amount
 */
function precisionInvoice(
    array $lines,
    float $percent,
    float $taxAmount,
    string $currency = 'EUR',
    int $amountDecimals = 2,
    float $prepaidAmount = 0.0,
): CanonicalInvoice {
    $base = InvoiceFactory::standardInvoice();
    $items = [];
    $taxable = 0.0;

    foreach ($lines as $index => [$quantity, $price, $amount]) {
        $items[] = new LineItem(
            id: (string) ($index + 1),
            name: 'Item '.($index + 1),
            quantity: $quantity,
            netPrice: $price,
            lineExtensionAmount: $amount,
            taxCategory: 'S',
            taxPercent: $percent,
        );
        $taxable += $amount;
    }

    return new CanonicalInvoice(
        number: 'PREC-1',
        issueDate: $base->issueDate,
        currency: $currency,
        seller: $base->seller,
        buyer: $base->buyer,
        lines: $items,
        taxBreakdowns: [new TaxBreakdown('S', $percent, $taxable, $taxAmount)],
        buyerReference: $base->buyerReference,
        prepaidAmount: $prepaidAmount,
        amountDecimals: $amountDecimals,
    );
}

function xmlValues(string $xml, string $localName): array
{
    $dom = new DOMDocument;
    $dom->loadXML($xml);

    $values = [];
    foreach ((new DOMXPath($dom))->query("//*[local-name()='{$localName}']") ?: [] as $node) {
        $values[] = $node->textContent;
    }

    return $values;
}

it('keeps the unit price (BT-146) at its own precision in UBL', function () {
    $xml = (new UblGenerator)->generate(precisionInvoice([[1000.0, 0.125, 125.0]], 20.0, 25.0))->contents;

    expect(xmlValues($xml, 'PriceAmount'))->toBe(['0.125']);
});

it('keeps the unit price (BT-146) at its own precision in CII', function () {
    $xml = (new CiiGenerator)->generate(precisionInvoice([[1000.0, 0.125, 125.0]], 20.0, 25.0))->contents;

    expect(xmlValues($xml, 'ChargeAmount'))->toBe(['0.125']);
});

it('formats a unit price with at least two and at most six decimals', function () {
    expect(Decimal::unitPrice(200.0))->toBe('200.00')
        ->and(Decimal::unitPrice(0.5))->toBe('0.50')
        ->and(Decimal::unitPrice(0.125))->toBe('0.125')
        ->and(Decimal::unitPrice(1.234567))->toBe('1.234567')
        ->and(fn () => Decimal::unitPrice(1.2345678, 'BT-146'))->toThrow(InvalidInvoice::class, 'BT-146');
});

it('keeps a four-decimal VAT rate in BT-119 and BT-152 in UBL', function () {
    $xml = (new UblGenerator)->generate(precisionInvoice([[1000.0, 0.125, 125.0]], 9.975, 12.47))->contents;

    expect(xmlValues($xml, 'Percent'))->toBe(['9.975', '9.975']);
});

it('keeps a four-decimal VAT rate in BT-119 and BT-152 in CII', function () {
    $xml = (new CiiGenerator)->generate(precisionInvoice([[1000.0, 0.125, 125.0]], 9.975, 12.47))->contents;

    expect(xmlValues($xml, 'RateApplicablePercent'))->toBe(['9.975', '9.975']);
});

it('formats a VAT rate with at least two decimals and refuses a fifth', function () {
    expect(Decimal::percent(21.0))->toBe('21.00')
        ->and(Decimal::percent(5.5))->toBe('5.50')
        ->and(Decimal::percent(9.975))->toBe('9.975')
        ->and(Decimal::percent(14.9975))->toBe('14.9975')
        ->and(fn () => Decimal::percent(9.97512, 'BT-119'))->toThrow(InvalidInvoice::class, 'BT-119');
});

it('refuses to render an amount that two decimals cannot represent', function () {
    $invoice = precisionInvoice([[1.0, 1.235, 1.235]], 20.0, 0.25);

    expect(fn () => (new UblGenerator)->generate($invoice))->toThrow(InvalidInvoice::class, 'VAT breakdown S (BT-116): 1.235')
        ->and(fn () => (new CiiGenerator)->generate($invoice))->toThrow(InvalidInvoice::class, 'Line 1 (BT-131): 1.235');
});

it('names the business term of the amount it refuses', function () {
    $invoice = precisionInvoice([[1.0, 1.0, 1.0]], 20.0, 0.2, prepaidAmount: 0.005);

    expect(fn () => (new UblGenerator)->generate($invoice))->toThrow(InvalidInvoice::class, 'BT-113');
});

it('does not mistake binary float noise for a third decimal', function () {
    $noisy = 0.1 + 0.2;

    expect(Decimal::amount($noisy))->toBe('0.30')
        ->and(Decimal::amount(12345678.91))->toBe('12345678.91')
        ->and(Decimal::percent(0.07 * 100))->toBe('7.00')
        ->and(Decimal::unitPrice(1.1 * 3))->toBe('3.30');

    $xml = (new UblGenerator)->generate(precisionInvoice([[3.0, 0.1, $noisy]], 20.0, 0.06))->contents;

    expect(xmlValues($xml, 'LineExtensionAmount'))->toBe(['0.30', '0.30']);
});

it('computes the totals of a three-decimal currency at three decimals', function () {
    $invoice = precisionInvoice([[1.0, 1.235, 1.235], [1.0, 2.001, 2.001]], 19.0, 0.615, 'TND', 3, prepaidAmount: 1.111);

    expect($invoice->lineExtensionAmount())->toBe(3.236)
        ->and($invoice->taxAmount())->toBe(0.615)
        ->and($invoice->taxInclusiveAmount())->toBe(3.851)
        ->and($invoice->payableAmount())->toBe(2.74);

    InvoiceValidator::assertConformsTo($invoice);
});

it('still refuses a three-decimal document in XML, whose amounts are limited to two decimals', function () {
    $invoice = precisionInvoice([[1.0, 1.235, 1.235]], 19.0, 0.235, 'TND', 3);

    expect(fn () => (new CiiGenerator)->generate($invoice))->toThrow(InvalidInvoice::class, 'BT-131');
});

it('renders a three-decimal currency whose amounts carry no third decimal', function () {
    $invoice = precisionInvoice([[1.0, 1.25, 1.25]], 20.0, 0.25, 'TND', 3);

    expect(xmlValues((new UblGenerator)->generate($invoice)->contents, 'PayableAmount'))->toBe(['1.50']);
});

it('validates and renders a zero-decimal currency at its own scale', function () {
    $invoice = precisionInvoice([[3.0, 33.666667, 101.0]], 10.0, 10.0, 'JPY', 0);

    expect($invoice->taxAmount())->toBe(10.0)
        ->and($invoice->payableAmount())->toBe(111.0);

    $xml = (new UblGenerator)->generate($invoice)->contents;

    expect(xmlValues($xml, 'PayableAmount'))->toBe(['111.00'])
        ->and(xmlValues($xml, 'PriceAmount'))->toBe(['33.666667']);
});

it('rounds the totals of a zero-decimal currency to whole units', function () {
    $invoice = precisionInvoice([[1.0, 1000.4, 1000.4]], 10.0, 100.0, 'JPY', 0);

    expect($invoice->lineExtensionAmount())->toBe(1000.0);
});

it('scales the arithmetic tolerance to the currency', function () {
    $threeDecimals = precisionInvoice([[1.0, 1.0, 1.0]], 20.0, 0.21, 'TND', 3);

    expect(implode(' ', (new InvoiceValidator)->violations($threeDecimals)))->toContain('BR-CO-17');
});

it('refuses an amount scale that no ISO 4217 currency uses', function (int $decimals) {
    expect(fn () => precisionInvoice([[1.0, 1.0, 1.0]], 20.0, 0.2, amountDecimals: $decimals))
        ->toThrow(InvalidInvoice::class, 'BT-5');
})->with([-1, 5]);

it('keeps a quantity (BT-129) at up to six decimals, trailing zeros trimmed', function () {
    expect(Decimal::quantity(0.00004))->toBe('0.00004')
        ->and(Decimal::quantity(1.234567))->toBe('1.234567')
        ->and(Decimal::quantity(1.2))->toBe('1.2')
        ->and(Decimal::quantity(3.0))->toBe('3.00');
});

it('emits a prorated quantity whose product still equals the line net amount', function () {
    $invoice = precisionInvoice([[1 / 3, 3000.0, 1000.0]], 20.0, 200.0);

    $quantity = xmlValues((new UblGenerator)->generate($invoice)->contents, 'InvoicedQuantity')[0];

    expect($quantity)->toBe('0.333333')
        ->and(abs((float) $quantity * 3000.0 - 1000.0))->toBeLessThanOrEqual(0.02);
});

it('checks the line net amount against the quantity as it will be emitted', function () {
    $invoice = precisionInvoice([[0.0000004, 1000000.0, 0.4]], 20.0, 0.08);

    expect(implode(' ', (new InvoiceValidator)->violations($invoice)))->toContain('Line 1 (BT-131)');
});

function baseQuantityInvoice(?float $baseQuantity, float $amount = 10.0): CanonicalInvoice
{
    $base = InvoiceFactory::standardInvoice();

    return new CanonicalInvoice(
        number: 'BASE-1',
        issueDate: $base->issueDate,
        currency: 'EUR',
        seller: $base->seller,
        buyer: $base->buyer,
        lines: [new LineItem('1', 'Screws', 200.0, 5.0, $amount, 'S', 20.0, baseQuantity: $baseQuantity)],
        taxBreakdowns: [new TaxBreakdown('S', 20.0, $amount, round($amount * 0.2, 2))],
        buyerReference: $base->buyerReference,
    );
}

it('divides the price by its base quantity (BT-149) when checking the line net amount', function () {
    expect((new InvoiceValidator)->violations(baseQuantityInvoice(100.0)))->toBe([])
        ->and(implode(' ', (new InvoiceValidator)->violations(baseQuantityInvoice(100.0, 1000.0))))->toContain('BT-131');
});

it('refuses a base quantity that is not above zero (PEPPOL-EN16931-R121)', function (float $baseQuantity) {
    expect(implode(' ', (new InvoiceValidator)->violations(baseQuantityInvoice($baseQuantity))))->toContain('BT-149');
})->with([0.0, -100.0]);

it('emits the base quantity in UBL and CII', function () {
    $invoice = baseQuantityInvoice(100.0);

    expect(xmlValues((new UblGenerator)->generate($invoice)->contents, 'BaseQuantity'))->toBe(['100.00'])
        ->and(xmlValues((new CiiGenerator)->generate($invoice)->contents, 'BasisQuantity'))->toBe(['100.00']);
});

it('checks the line net amount against the base quantity as it will be emitted', function () {
    $base = InvoiceFactory::standardInvoice();
    $invoice = new CanonicalInvoice(
        number: 'BASE-2',
        issueDate: $base->issueDate,
        currency: 'EUR',
        seller: $base->seller,
        buyer: $base->buyer,
        lines: [new LineItem('1', 'Item', 1.0, 1000000.0, 3000000.0, 'S', 20.0, baseQuantity: 1 / 3)],
        taxBreakdowns: [new TaxBreakdown('S', 20.0, 3000000.0, 600000.0)],
        buyerReference: $base->buyerReference,
    );

    expect(implode(' ', (new InvoiceValidator)->violations($invoice)))->toContain('Line 1 (BT-131)');
});

it('refuses a base quantity that is not a finite number', function (float $baseQuantity) {
    expect(implode(' ', (new InvoiceValidator)->violations(baseQuantityInvoice($baseQuantity))))->toContain('lines[0].baseQuantity: ');
})->with([NAN, INF]);

it('refuses a base quantity above zero that is emitted as zero', function (float $baseQuantity) {
    $invoice = baseQuantityInvoice($baseQuantity);

    expect(implode(' ', (new InvoiceValidator)->violations($invoice)))->toContain('BT-149')
        ->and(fn () => (new UblGenerator)->generate($invoice))->toThrow(InvalidInvoice::class, 'BT-149')
        ->and(fn () => (new CiiGenerator)->generate($invoice))->toThrow(InvalidInvoice::class, 'BT-149');
})->with([1e-7, 4e-7]);

it('accepts a line net amount up to 0.02 from quantity × price (PEPPOL-EN16931-R120)', function () {
    expect((new InvoiceValidator)->violations(precisionInvoice([[5.0, 200.0, 1000.02]], 21.0, 210.0)))->toBe([])
        ->and(implode(' ', (new InvoiceValidator)->violations(precisionInvoice([[5.0, 200.0, 1000.03]], 21.0, 210.01))))->toContain('BT-131');
});

it('accepts a VAT amount up to two minor units from taxable × rate (BR-CO-17)', function () {
    expect((new InvoiceValidator)->violations(precisionInvoice([[5.0, 200.0, 1000.0]], 21.0, 210.02)))->toBe([])
        ->and(implode(' ', (new InvoiceValidator)->violations(precisionInvoice([[5.0, 200.0, 1000.0]], 21.0, 210.03))))->toContain('BR-CO-17');
});

it('allows the line net amount 0.02 whatever the currency scale (PEPPOL-EN16931-R120)', function () {
    $yen = precisionInvoice([[3.0, 333.35, 1000.0]], 10.0, 100.0, 'JPY', 0);
    $dinar = precisionInvoice([[1.0, 1.015, 1.0]], 10.0, 0.1, 'TND', 3);

    expect(implode(' ', (new InvoiceValidator)->violations($yen)))->toContain('BT-131')
        ->and(implode(' ', (new InvoiceValidator)->violations($dinar)))->not->toContain('BT-131');
});
