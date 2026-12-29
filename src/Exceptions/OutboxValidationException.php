<?php

namespace OpenTally\BagistoTallySync\Exceptions;

use RuntimeException;

class OutboxValidationException extends RuntimeException
{
    /**
     * Create a new outbox validation exception instance.
     *
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $statusCode = 422,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}
