<?php

declare(strict_types=1);

namespace Vimatech\EInvoicing\Exceptions;

/**
 * The partner answered with a success status and a body the driver cannot read.
 */
final class UnreadableResponse extends NetworkException
{
    private function __construct(
        public readonly string $network,
        public readonly int $status,
        public readonly string $body,
        string $message,
    ) {
        parent::__construct($message);
    }

    /** The partner may have accepted the document: resending it may transmit it twice. */
    public static function afterSubmission(string $network, int $status, string $body): self
    {
        return new self($network, $status, $body, sprintf(
            'The "%s" network answered HTTP %d to a submission with a body that is not a JSON object, so whether it accepted the document is unknown. Reconcile with the partner; do not send it again blindly.',
            $network,
            $status,
        ));
    }

    public static function afterRead(string $network, int $status, string $body): self
    {
        return new self($network, $status, $body, sprintf(
            'The "%s" network answered HTTP %d with a body that is not JSON, so it could not be read.',
            $network,
            $status,
        ));
    }
}
