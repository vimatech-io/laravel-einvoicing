<?php

declare(strict_types=1);

namespace Vimatech\EInvoicing\Exceptions;

use Throwable;

/**
 * The partner answered and refused the request (HTTP 400 or 422): sending it again unchanged is
 * refused again, unlike the transport failures a plain NetworkException reports.
 */
final class RequestRefused extends NetworkException
{
    /**
     * @param  array<string, mixed>  $payload  The partner's decoded response body.
     */
    public function __construct(
        public readonly string $network,
        public readonly int $status,
        public readonly ?string $reason,
        public readonly array $payload,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf('The "%s" network refused the request (HTTP %d): %s', $network, $status, $reason ?? 'no reason given'),
            0,
            $previous,
        );
    }
}
