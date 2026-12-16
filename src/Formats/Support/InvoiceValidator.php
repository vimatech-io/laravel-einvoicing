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
    /** Rounding slack absorbed by the arithmetic checks, in units of the currency's smallest amount. */
    private const TOLERANCE_UNITS = 2;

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
            && $invoice->buyerReference === null
            && $invoice->orderReference === null) {
            $violations[] = 'PEPPOL-EN16931-R003: a buyer reference (BT-10) or a purchase order reference (BT-13) must be provided for Peppol BIS Billing 3.0';
        }

        if ($invoice->precedingInvoiceReference !== null && trim($invoice->precedingInvoiceReference->number) === '') {
            $violations[] = 'BR-55 (BT-25): a preceding invoice reference must carry the number of the referenced invoice';
        }

        $this->validateParty($violations, 'Seller', $invoice->seller, $profile);
        $this->validateParty($violations, 'Buyer', $invoice->buyer, $profile);

        if ($invoice->lines === []) {
            $violations[] = 'BG-25: at least one invoice line is required';
        }

        if ($invoice->taxBreakdowns === []) {
            $violations[] = 'BG-23: at least one VAT breakdown is required';
        }

        foreach ($invoice->lines as $index => $line) {
            $this->validateLine($violations, $index, $line, $invoice->amountDecimals);
        }

        foreach ($invoice->taxBreakdowns as $index => $breakdown) {
            $this->validateBreakdown($violations, $index, $breakdown, $invoice);
        }

        $this->validateTotals($violations, $invoice);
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
    private function validateLine(array &$violations, int $index, LineItem $line, int $decimals): void
    {
        $position = $line->id !== '' ? $line->id : (string) ($index + 1);

        if (trim($line->id) === '') {
            $violations[] = "Line {$position} (BT-126): a line identifier is required";
        }

        if (trim($line->name) === '') {
            $violations[] = "Line {$position} (BT-153): an item name is required";
        }

        if ($line->taxCategory === '') {
            $violations[] = "Line {$position} (BT-151): a VAT category code is required";
        }

        if ($line->taxPercent < 0) {
            $violations[] = "Line {$position} (BT-152): the VAT rate cannot be negative";
        }

        $rateViolation = self::lineRateViolation(VatCategory::tryFrom($line->taxCategory), $line->taxPercent);
        if ($rateViolation !== null) {
            $violations[] = "Line {$position} {$rateViolation}";
        }

        if (! is_finite($line->quantity)) {
            $violations[] = "Line {$position} (BT-129): the quantity must be a finite number";

            return;
        }

        $baseQuantity = $line->baseQuantity ?? 1.0;
        if (! is_finite($baseQuantity) || $baseQuantity <= 0) {
            $violations[] = "Line {$position} (BT-149): the price base quantity must be a finite number greater than zero";

            return;
        }

        $expected = round((float) Decimal::quantity($line->quantity) * $line->netPrice / (float) Decimal::quantity($baseQuantity), $decimals);
        if (abs($expected - round($line->lineExtensionAmount, $decimals)) > self::tolerance($decimals)) {
            $violations[] = "Line {$position} (BT-131): net amount {$line->lineExtensionAmount} does not match quantity × price ÷ base quantity ({$expected})";
        }
    }

    /**
     * @param  list<string>  $violations
     */
    private function validateBreakdown(array &$violations, int $index, TaxBreakdown $breakdown, CanonicalInvoice $invoice): void
    {
        $category = $breakdown->category;
        $label = 'VAT breakdown #'.($index + 1)." ({$category})";

        if ($category === '') {
            $violations[] = "{$label}: a VAT category code is required";

            return;
        }

        $vatCategory = VatCategory::tryFrom($category);

        if ($vatCategory?->requiresPositiveRate() === true && $breakdown->percent <= 0) {
            $violations[] = "{$label} (BT-119): category {$category} requires a VAT rate greater than zero";
        }

        if ($vatCategory?->requiresZeroRate() === true && $breakdown->percent !== 0.0) {
            $violations[] = "{$label} (BT-119): category {$category} requires a zero VAT rate";
        }

        if ($vatCategory?->requiresExemptionReason() === true
            && $breakdown->exemptionReason === null
            && $breakdown->exemptionReasonCode === null) {
            $violations[] = "{$label} ({$vatCategory->rule('10')}): an exemption reason or reason code is required";
        }

        if ($vatCategory === VatCategory::StandardRated && ! $invoice->seller->hasVatId()) {
            $violations[] = 'BR-S-02: the seller VAT identifier (BT-31) is required when standard-rated VAT is applied';
        }

        $decimals = $invoice->amountDecimals;
        $expectedTax = round($breakdown->taxableAmount * $breakdown->percent / 100, $decimals);
        if (abs($expectedTax - round($breakdown->taxAmount, $decimals)) > self::tolerance($decimals)) {
            $violations[] = "{$label} (BR-CO-17): VAT amount {$breakdown->taxAmount} does not match taxable {$breakdown->taxableAmount} × {$breakdown->percent}% ({$expectedTax})";
        }
    }

    /**
     * @param  list<string>  $violations
     */
    private function validateTotals(array &$violations, CanonicalInvoice $invoice): void
    {
        if ($invoice->lines === [] || $invoice->taxBreakdowns === []) {
            return;
        }

        $lineSum = $invoice->lineExtensionAmount();
        $taxableSum = round(array_sum(array_map(
            static fn (TaxBreakdown $tax): float => $tax->taxableAmount,
            $invoice->taxBreakdowns,
        )), $invoice->amountDecimals);

        if (abs($lineSum - $taxableSum) > self::tolerance($invoice->amountDecimals)) {
            $violations[] = "BR-CO-10: the sum of line net amounts ({$lineSum}) must equal the sum of VAT taxable amounts ({$taxableSum})";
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

        /** @var array<string, array<string, float>> $lineSums category => rate => sum of line net amounts */
        $lineSums = [];
        foreach ($invoice->lines as $line) {
            $rate = self::groupRate($line->taxCategory, $line->taxPercent);
            $lineSums[$line->taxCategory][$rate] = ($lineSums[$line->taxCategory][$rate] ?? 0.0) + $line->lineExtensionAmount;
        }

        /** @var array<string, array<string, true>> $declared */
        $declared = [];
        foreach ($invoice->taxBreakdowns as $index => $breakdown) {
            $category = $breakdown->category;
            $rate = self::groupRate($category, $breakdown->percent);
            $declared[$category][$rate] = true;

            if (! isset($lineSums[$category][$rate])) {
                continue;
            }

            $expected = round($lineSums[$category][$rate], $decimals);
            if (abs($expected - round($breakdown->taxableAmount, $decimals)) > self::tolerance($decimals)) {
                $violations[] = 'VAT breakdown #'.($index + 1).' ('.self::rule($category, '08')."): taxable amount {$breakdown->taxableAmount} does not equal the sum of the line net amounts in category ".self::describe($category, $rate)." ({$expected})";
            }
        }

        foreach (array_unique([...array_keys($lineSums), ...array_keys($declared)]) as $category) {
            $category = (string) $category;
            $lineRates = array_keys(array_diff_key($lineSums[$category] ?? [], $declared[$category] ?? []));
            $declaredRates = array_keys(array_diff_key($declared[$category] ?? [], $lineSums[$category] ?? []));

            $violation = match (true) {
                $lineRates !== [] && ! isset($declared[$category]) => self::rule($category, '01').': lines in category '.self::describe($category, ...$lineRates).' have no VAT breakdown (BG-23) of that category',
                $lineRates !== [] && $declaredRates !== [] => self::rule($category, '08').': lines in category '.self::describe($category, ...$lineRates).' are declared in the VAT breakdown at '.self::describe($category, ...$declaredRates),
                $lineRates !== [] => self::rule($category, '08').': lines in category '.self::describe($category, ...$lineRates).' have no VAT breakdown (BG-23) at that rate',
                $declaredRates !== [] => self::rule($category, '08').': the VAT breakdown declares category '.self::describe($category, ...$declaredRates).', which no line carries',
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
            : (string) round($percent, Decimal::PERCENT_DECIMALS);
    }

    private static function describe(string $category, int|string ...$rates): string
    {
        return $rates === ['any'] ? $category : $category.' at '.implode('%, ', $rates).'%';
    }

    private static function rule(string $category, string $number): string
    {
        return VatCategory::tryFrom($category)?->rule($number) ?? 'BG-23';
    }

    private static function tolerance(int $decimals): float
    {
        return self::TOLERANCE_UNITS / 10 ** $decimals;
    }
}
