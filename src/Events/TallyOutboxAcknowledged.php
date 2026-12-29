<?php

namespace OpenTally\BagistoTallySync\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TallyOutboxAcknowledged
{
    use Dispatchable, SerializesModels;

    /**
     * Create a new event instance.
     */
    public function __construct(
        public readonly int $jobId,
        public readonly int $companyId,
        public readonly string $status,
        public readonly ?string $tallyGuid = null,
    ) {}
}
