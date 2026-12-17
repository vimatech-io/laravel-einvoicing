<?php

declare(strict_types=1);

namespace Vimatech\EInvoicing\Formats\Support;

/**
 * @internal
 */
final class Text
{
    /**
     * A blank value is absent: emitting it would leave an empty element (PEPPOL-EN16931-R008).
     *
     * @phpstan-assert-if-true string $value
     */
    public static function filled(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }
}
