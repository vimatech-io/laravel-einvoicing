<?php

declare(strict_types=1);

namespace Vimatech\EInvoicing\Exceptions;

/**
 * The partner answered with a success status the driver cannot read: the request may have been
 * accepted, so sending it again blindly may transmit it twice.
 */
final class UnreadableResponse extends NetworkException
{
    public function __construct(
        public readonly string $network,
        public readonly int $status,
        public readonly string $body,
    ) {
        parent::__construct(sprintf(
            'The "%s" network answered HTTP %d with a body that is not a JSON document, so whether it accepted the request is unknown. Check with the partner before sending it again.',
            $network,
            $status,
        ));
    }
}
