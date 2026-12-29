<?php

namespace OpenTally\BagistoTallySync\Exceptions;

use RuntimeException;

class PairingException extends RuntimeException
{
    /**
     * Create a new pairing exception instance.
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $statusCode = 401,
    ) {
        parent::__construct($message);
    }
}
