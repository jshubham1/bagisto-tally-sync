<?php

namespace OpenTally\BagistoTallySync\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TallyBackupVerified
{
    use Dispatchable, SerializesModels;

    /**
     * Create a new event instance.
     */
    public function __construct(
        public readonly int $snapshotId,
        public readonly int $companyId,
        public readonly string $backupUuid,
        public readonly string $retentionTier,
    ) {}
}
