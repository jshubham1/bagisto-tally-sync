<?php

namespace OpenTally\BagistoTallySync\Exceptions;

use RuntimeException;

class BackupException extends RuntimeException
{
    /**
     * Create a new backup exception instance.
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $statusCode = 422,
    ) {
        parent::__construct($message);
    }
}
