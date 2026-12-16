<?php

declare(strict_types=1);

namespace Vimatech\EInvoicing\Formats\Support;

use Vimatech\EInvoicing\Dtos\CanonicalInvoice;
use Vimatech\EInvoicing\Dtos\LineItem;
use Vimatech\EInvoicing\Dtos\Party;
use Vimatech\EInvoicing\Dtos\PrecedingInvoiceReference;
use Vimatech\EInvoicing\Dtos\TaxBreakdown;

/**
 * @internal Checks every value a document renders, before any business rule reads it.
 */
final class RenderedValues
{
    /** Anything outside the XML 1.0 Char production; preg_match() also fails on invalid UTF-8. */
    private const NOT_XML_TEXT = '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u';

    /**
     * @return list<string>
     */
    public static function nonFiniteNumbers(CanonicalInvoice $invoice): array
    {
        $violations = [];

        foreach (self::values($invoice) as $path => $value) {
            if (is_float($value) && ! is_finite($value)) {
                $violations[] = sprintf('%s: %s is not a finite number', $path, var_export($value, true));
            }
        }

        return $violations;
    }

    /**
     * @return list<string>
     */
    public static function unrepresentableText(CanonicalInvoice $invoice): array
    {
        $violations = [];

        foreach (self::values($invoice) as $path => $value) {
            if (is_string($value) && preg_match(self::NOT_XML_TEXT, $value) !== 0) {
                $violations[] = "{$path}: the text is not valid UTF-8 or contains a control character, which XML 1.0 cannot carry";
            }
        }

        return $violations;
    }

    /**
     * The metadata is never rendered, and only package DTOs are entered, so a consumer's object
     * graph is never walked.
     *
     * @return iterable<string, mixed>
     */
    private static function values(CanonicalInvoice|Party|LineItem|TaxBreakdown|PrecedingInvoiceReference $dto, string $prefix = ''): iterable
    {
        foreach (get_object_vars($dto) as $name => $value) {
            $path = $prefix.$name;

            if ($dto instanceof CanonicalInvoice && $name === 'metadata') {
                continue;
            }

            if ($value instanceof Party || $value instanceof PrecedingInvoiceReference) {
                yield from self::values($value, "{$path}.");
            } elseif (is_array($value)) {
                foreach ($value as $index => $item) {
                    if ($item instanceof LineItem || $item instanceof TaxBreakdown) {
                        yield from self::values($item, "{$path}[{$index}].");
                    }
                }
            } else {
                yield $path => $value;
            }
        }
    }
}
