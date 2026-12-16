<?php

declare(strict_types=1);

namespace Vimatech\EInvoicing\Formats\Support;

/**
 * @internal The EN 16931 VAT category codes (UNCL5305 subset) and the rules each one carries.
 */
enum VatCategory: string
{
    case StandardRated = 'S';
    case ZeroRated = 'Z';
    case Exempt = 'E';
    case ReverseCharge = 'AE';
    case IntraCommunitySupply = 'K';
    case ExportOutsideEu = 'G';
    case NotSubjectToVat = 'O';
    case Igic = 'L';
    case Ipsi = 'M';

    public static function lineCarriesRate(string $code): bool
    {
        return self::tryFrom($code) !== self::NotSubjectToVat;
    }

    /** The infix of this category's EN 16931 rules: BR-IC-05 governs category K. */
    public function rule(string $number): string
    {
        $infix = match ($this) {
            self::IntraCommunitySupply => 'IC',
            self::Igic => 'IG',
            self::Ipsi => 'IP',
            default => $this->value,
        };

        return "BR-{$infix}-{$number}";
    }

    public function requiresPositiveRate(): bool
    {
        return $this === self::StandardRated;
    }

    /** Also decides grouping: EN 16931 sums these categories across rates (BR-Z-08), the others per rate (BR-S-08). */
    public function requiresZeroRate(): bool
    {
        return in_array($this, [self::ZeroRated, self::Exempt, self::ReverseCharge, self::IntraCommunitySupply, self::ExportOutsideEu, self::NotSubjectToVat], true);
    }

    public function requiresExemptionReason(): bool
    {
        return in_array($this, [self::Exempt, self::ReverseCharge, self::IntraCommunitySupply, self::ExportOutsideEu, self::NotSubjectToVat], true);
    }
}
