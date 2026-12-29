<?php

namespace OpenTally\BagistoTallySync\Exceptions;

use RuntimeException;

class IngestException extends RuntimeException
{
    /**
     * Create a new ingest exception instance.
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $statusCode = 409,
    ) {
        parent::__construct($message);
    }
}
