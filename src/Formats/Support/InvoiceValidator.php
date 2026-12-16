<?php

declare(strict_types=1);

namespace Vimatech\EInvoicing\Formats\Support;

use Vimatech\EInvoicing\Dtos\CanonicalInvoice;
use Vimatech\EInvoicing\Dtos\LineItem;
use Vimatech\EInvoicing\Dtos\Party;
use Vimatech\EInvoicing\Dtos\TaxBreakdown;
use Vimatech\EInvoicing\Enums\ValidationProfile;
use Vimatech\EInvoicing\Exceptions\InvalidInvoice;

/**
 * Native mandatory-field and arithmetic validation for the EN 16931 core, plus
 * the additional rules of the selected profile.
 *
 * This implements the subset of the rules the package emits; it is not a full
 * Schematron engine. It exists to fail fast with actionable messages before a
 * document is ever rendered or transmitted.
 */
final class InvoiceValidator
{
    /** PEPPOL-EN16931-R120: 0.02 in any currency, not a number of its smallest units. */
    private const LINE_SLACK = 0.02;

    /** Stricter than BR-CO-17, which allows anything under one whole unit. */
    private const TAX_TOLERANCE_UNITS = 2;

    /** Binary noise on a float comparison, far below any currency's smallest unit. */
    private const FLOAT_NOISE = 1e-6;

    /**
     * @throws InvalidInvoice
     */
    public static function assertConformsTo(
        CanonicalInvoice $invoice,
        ValidationProfile $profile = ValidationProfile::En16931,
    ): void {
        $violations = (new self)->violations($invoice, $profile);

        if ($violations !== []) {
            throw InvalidInvoice::withViolations($violations);
        }
    }

    /**
     * @deprecated 2.2.0 Use assertConformsTo() with a ValidationProfile. Removed in 3.0.0.
     *
     * @throws InvalidInvoice
     */
    public static function assert(CanonicalInvoice $invoice, bool $requireElectronicAddress = false): void
    {
        self::assertConformsTo($invoice, self::profileFor($requireElectronicAddress));
    }

    /**
     * @deprecated 2.2.0 Use violations() with a ValidationProfile. Removed in 3.0.0.
     *
     * @return list<string>
     */
    public function collect(CanonicalInvoice $invoice, bool $requireElectronicAddress = false): array
    {
        return $this->violations($invoice, self::profileFor($requireElectronicAddress));
    }

    private static function profileFor(bool $requireElectronicAddress): ValidationProfile
    {
        return $requireElectronicAddress
            ? ValidationProfile::PeppolBis
            : ValidationProfile::En16931;
    }

    /**
     * @return list<string>
     */
    public function violations(
        CanonicalInvoice $invoice,
        ValidationProfile $profile = ValidationProfile::En16931,
    ): array {
        $violations = [];

        if (trim($invoice->number) === '') {
            $violations[] = 'BT-1: invoice number is required';
        }

        if (! preg_match('/^[A-Z]{3}$/', $invoice->currency)) {
            $violations[] = 'BT-5: a 3-letter ISO 4217 currency code is required';
        }

        if (! in_array($invoice->typeCode, [CanonicalInvoice::TYPE_INVOICE, CanonicalInvoice::TYPE_CREDIT_NOTE], true)) {
            $violations[] = 'BT-3: unsupported document type code '.$invoice->typeCode;
        }

        if ($profile === ValidationProfile::PeppolBis
            && ! Text::filled($invoice->buyerReference)
            && ! Text::filled($invoice->orderReference)) {
            $violations[] = 'PEPPOL-EN16931-R003: a buyer reference (BT-10) or a purchase order reference (BT-13) must be provided for Peppol BIS Billing 3.0';
        }

        if ($invoice->precedingInvoiceReference !== null && trim($invoice->precedingInvoiceReference->number) === '') {
            $violations[] = 'BR-55 (BT-25): a preceding invoice reference must carry the number of the referenced invoice';
        }

        $this->validateParty($violations, 'Seller', $invoice->seller, $profile);
        $this->validateParty($violations, 'Buyer', $invoice->buyer, $profile);

        $nonFinite = RenderedValues::nonFiniteNumbers($invoice);
        array_push($violations, ...$nonFinite, ...RenderedValues::unrepresentableText($invoice));

        if ($invoice->prepaidAmount < 0) {
            $violations[] = "BT-113: the paid amount cannot be negative, got {$invoice->prepaidAmount}";
        }

        if ($invoice->lines === []) {
            $violations[] = 'BG-25: at least one invoice line is required';
        }

        if ($invoice->taxBreakdowns === []) {
            $violations[] = 'BG-23: at least one VAT breakdown is required';
        }

        foreach ($invoice->lines as $index => $line) {
            $this->validateLine($violations, $index, $line);
        }

        foreach ($invoice->taxBreakdowns as $index => $breakdown) {
            $this->validateBreakdown($violations, $index, $breakdown);
        }

        $this->validateVatIdentifiers($violations, $invoice);

        if ($nonFinite !== []) {
            return $violations;
        }

        foreach ($invoice->lines as $index => $line) {
            $this->validateLineAmount($violations, $index, $line);
        }

        foreach ($invoice->taxBreakdowns as $index => $breakdown) {
            $this->validateBreakdownAmounts($violations, $index, $breakdown, $invoice->amountDecimals);
        }

        $this->validateBreakdownCoverage($violations, $invoice);

        return $violations;
    }

    /**
     * @param  list<string>  $violations
     */
    private function validateParty(array &$violations, string $role, Party $party, ValidationProfile $profile): void
    {
        if (trim($party->name) === '') {
            $violations[] = "{$role}: name is required";
        }

        if (! preg_match('/^[A-Z]{2}$/', $party->countryCode)) {
            $violations[] = "{$role}: a 2-letter ISO 3166-1 country code is required";
        }

        if ($profile === ValidationProfile::PeppolBis && ! $party->hasElectronicAddress()) {
            $violations[] = "{$role}: an electronic address (endpoint id + scheme) is required for Peppol BIS Billing 3.0";
        }
    }

    /**
     * @param  list<string>  $violations
     */
    private function validateLine(array &$violations, int $index, LineItem $line): void
    {
        $position = self::position($index, $line);

        if (trim($line->id) === '') {
            $violations[] = "Line {$position} (BT-126): a line identifier is required";
        }

        if (trim($line->name) === '') {
            $violations[] = "Line {$position} (BT-153): an item name is required";
        }

        if ($line->taxCategory === '') {
            $violations[] = "Line {$position} (BT-151): a VAT category code is required";
        } elseif (VatCategory::tryFrom($line->taxCategory) === null) {
            $violations[] = "Line {$position} (BR-CL-18): ".self::unknownCategory($line->taxCategory);
        }

        if ($line->taxPercent < 0) {
            $violations[] = "Line {$position} (BT-152): the VAT rate cannot be negative";
        }

        $rateViolation = self::lineRateViolation(VatCategory::tryFrom($line->taxCategory), $line->taxPercent);
        if ($rateViolation !== null) {
            $violations[] = "Line {$position} {$rateViolation}";
        }

        if ($line->netPrice < 0) {
            $violations[] = "Line {$position} (BR-27): the item net price (BT-146) cannot be negative, got {$line->netPrice}; carry the sign on the quantity (BT-129)";
        }
    }

    /**
     * @param  list<string>  $violations
     */
    private function validateLineAmount(array &$violations, int $index, LineItem $line): void
    {
        $position = self::position($index, $line);
        $baseQuantity = (float) Decimal::quantity($line->baseQuantity ?? 1.0);
        if ($baseQuantity <= 0) {
            $violations[] = "Line {$position} (BT-149): the price base quantity must be greater than zero at the six decimals it is emitted with, got {$line->baseQuantity}";

            return;
        }

        $expected = (float) Decimal::quantity($line->quantity) * $line->netPrice / $baseQuantity;
        if (abs($line->lineExtensionAmount - $expected) > self::LINE_SLACK + self::FLOAT_NOISE) {
            $violations[] = "Line {$position} (BT-131): net amount {$line->lineExtensionAmount} does not match quantity × price ÷ base quantity (".round($expected, 6).')';
        }
    }

    /**
     * @param  list<string>  $violations
     */
    private function validateBreakdown(array &$violations, int $index, TaxBreakdown $breakdown): void
    {
        $category = $breakdown->category;
        $label = self::label($index, $breakdown);

        if ($category === '') {
            $violations[] = "{$label}: a VAT category code is required";

            return;
        }

        $vatCategory = VatCategory::tryFrom($category);

        if ($vatCategory === null) {
            $violations[] = "{$label} (BR-CL-17): ".self::unknownCategory($category);
        }

        if ($vatCategory?->requiresPositiveRate() === true && $breakdown->percent <= 0) {
            $violations[] = "{$label} (BT-119): category {$category} requires a VAT rate greater than zero";
        }

        if ($vatCategory?->requiresZeroRate() === true && $breakdown->percent !== 0.0) {
            $violations[] = "{$label} (BT-119): category {$category} requires a zero VAT rate";
        }

        if ($vatCategory?->requiresExemptionReason() === true
            && ! Text::filled($breakdown->exemptionReason)
            && ! Text::filled($breakdown->exemptionReasonCode)) {
            $violations[] = "{$label} ({$vatCategory->rule('10')}): an exemption reason or reason code is required";
        }

    }

    /**
     * @param  list<string>  $violations
     */
    private function validateBreakdownAmounts(array &$violations, int $index, TaxBreakdown $breakdown, int $decimals): void
    {
        $label = self::label($index, $breakdown);
        $vatCategory = VatCategory::tryFrom($breakdown->category);

        if ($vatCategory?->requiresZeroRate() === true) {
            if (self::minorUnits($breakdown->taxAmount, $decimals) !== 0) {
                $violations[] = "{$label} ({$vatCategory->rule('09')}): category {$breakdown->category} carries no VAT, so its VAT amount must be 0, got {$breakdown->taxAmount}";
            }

            return;
        }

        $expectedTax = $breakdown->taxableAmount * $breakdown->percent / 100;
        if (abs(self::minorUnits($breakdown->taxAmount, $decimals) - self::minorUnits($expectedTax, $decimals)) > self::TAX_TOLERANCE_UNITS) {
            $violations[] = "{$label} (BR-CO-17): VAT amount {$breakdown->taxAmount} does not match taxable {$breakdown->taxableAmount} × {$breakdown->percent}% (".round($expectedTax, $decimals).')';
        }
    }

    /**
     * @param  list<string>  $violations
     */
    private function validateVatIdentifiers(array &$violations, CanonicalInvoice $invoice): void
    {
        $categories = array_values(array_unique(array_map(
            static fn (LineItem|TaxBreakdown $item): string => $item instanceof LineItem ? $item->taxCategory : $item->category,
            [...$invoice->lines, ...$invoice->taxBreakdowns],
        )));
        $lineCategories = array_map(static fn (LineItem $line): ?VatCategory => VatCategory::tryFrom($line->taxCategory), $invoice->lines);
        $seller = $invoice->seller;
        $buyer = $invoice->buyer;

        if (in_array(VatCategory::NotSubjectToVat->value, $categories, true) && count($categories) > 1) {
            $others = implode(', ', array_diff($categories, [VatCategory::NotSubjectToVat->value]));
            $violations[] = "BR-O-11, BR-O-12: an invoice in category O (not subject to VAT) carries no other VAT category, found {$others}; issue them on separate invoices";

            return;
        }

        if (in_array(VatCategory::NotSubjectToVat, $lineCategories, true) && ($seller->hasVatId() || $buyer->hasVatId())) {
            $violations[] = 'BR-O-02: an invoice not subject to VAT carries no VAT identifier; remove the seller (BT-31) and buyer (BT-48) VAT identifiers';
        }

        if (in_array(VatCategory::StandardRated, $lineCategories, true) && ! $seller->hasVatId()) {
            $violations[] = 'BR-S-02: the seller VAT identifier (BT-31) is required when standard-rated VAT is applied';
        }

        if (in_array(VatCategory::ReverseCharge, $lineCategories, true)
            && (! $seller->hasVatId() || (! $buyer->hasVatId() && ! Text::filled($buyer->legalRegistrationId)))) {
            $violations[] = 'BR-AE-02: reverse charge requires the seller VAT identifier (BT-31), and the buyer VAT identifier (BT-48) or legal registration identifier (BT-47)';
        }
    }

    private static function lineRateViolation(?VatCategory $category, float $percent): ?string
    {
        return match (true) {
            $category === VatCategory::NotSubjectToVat && $percent !== 0.0 => "({$category->rule('05')}): a line not subject to VAT carries no VAT rate, so its rate of {$percent}% cannot be emitted; set it to 0",
            $category?->requiresZeroRate() === true && $percent !== 0.0 => "({$category->rule('05')}): category {$category->value} requires a zero VAT rate (BT-152)",
            default => null,
        };
    }

    /**
     * Lines are grouped as EN 16931 groups them, so a cause already reported on the line (a wrong
     * rate in a zero-rated category) is not reported again here.
     *
     * @param  list<string>  $violations
     */
    private function validateBreakdownCoverage(array &$violations, CanonicalInvoice $invoice): void
    {
        if ($invoice->lines === [] || $invoice->taxBreakdowns === []) {
            return;
        }

        $decimals = $invoice->amountDecimals;

        /** @var array<string, array<string, int>> $lineSums category => rate => sum of line net amounts, in minor units */
        $lineSums = [];
        foreach ($invoice->lines as $line) {
            $rate = self::groupRate($line->taxCategory, $line->taxPercent);
            $lineSums[$line->taxCategory][$rate] = ($lineSums[$line->taxCategory][$rate] ?? 0) + self::minorUnits($line->lineExtensionAmount, $decimals);
        }

        /** @var array<string, array<string, bool>> $declared category => rate => whether a taxable amount is declared */
        $declared = [];
        foreach ($invoice->taxBreakdowns as $index => $breakdown) {
            $category = $breakdown->category;
            $rate = self::groupRate($category, $breakdown->percent);
            $declared[$category][$rate] = ($declared[$category][$rate] ?? false) || self::minorUnits($breakdown->taxableAmount, $decimals) !== 0;

            if (! isset($lineSums[$category][$rate])) {
                continue;
            }

            if (self::minorUnits($breakdown->taxableAmount, $decimals) !== $lineSums[$category][$rate]) {
                $expected = $lineSums[$category][$rate] / 10 ** $decimals;
                $violations[] = 'VAT breakdown #'.($index + 1).' ('.self::rule($category, '08')."): taxable amount {$breakdown->taxableAmount} does not equal the sum of the line net amounts in category ".self::describe($category, $rate)." ({$expected})";
            }
        }

        foreach (array_unique([...array_keys($lineSums), ...array_keys($declared)]) as $category) {
            $category = (string) $category;
            $lineRates = array_keys(array_diff_key($lineSums[$category] ?? [], $declared[$category] ?? []));
            $undeclared = array_diff_key($declared[$category] ?? [], $lineSums[$category] ?? []);
            $declaredRates = array_keys($undeclared);

            $violation = match (true) {
                $lineRates !== [] && ! isset($declared[$category]) => self::rule($category, '01').': lines in category '.self::describe($category, ...$lineRates).' have no VAT breakdown (BG-23) of that category',
                $lineRates !== [] && $declaredRates !== [] => self::rule($category, '08').': lines in category '.self::describe($category, ...$lineRates).' are declared in the VAT breakdown at '.self::describe($category, ...$declaredRates),
                $lineRates !== [] => self::rule($category, '08').': lines in category '.self::describe($category, ...$lineRates).' have no VAT breakdown (BG-23) at that rate',
                $declaredRates !== [] => (in_array(true, $undeclared, true) ? self::rule($category, '08') : 'BG-23').': the VAT breakdown declares category '.self::describe($category, ...$declaredRates).', which no line carries',
                default => null,
            };

            if ($violation !== null) {
                $violations[] = $violation;
            }
        }
    }

    private static function groupRate(string $category, float $percent): string
    {
        return VatCategory::tryFrom($category)?->requiresZeroRate() === true
            ? 'any'
            : (string) (round($percent, Decimal::PERCENT_DECIMALS) + 0.0);
    }

    private static function position(int $index, LineItem $line): string
    {
        return $line->id !== '' ? $line->id : (string) ($index + 1);
    }

    private static function label(int $index, TaxBreakdown $breakdown): string
    {
        return 'VAT breakdown #'.($index + 1)." ({$breakdown->category})";
    }

    private static function describe(string $category, int|string ...$rates): string
    {
        return $rates === ['any'] ? $category : $category.' at '.implode('%, ', $rates).'%';
    }

    private static function rule(string $category, string $number): string
    {
        return VatCategory::tryFrom($category)?->rule($number) ?? 'BG-23';
    }

    private static function minorUnits(float $amount, int $decimals): int
    {
        return (int) round($amount * 10 ** $decimals);
    }

    private static function unknownCategory(string $code): string
    {
        return "\"{$code}\" is not a VAT category code EN 16931 accepts (".implode(', ', VatCategory::codes()).')';
    }
}
