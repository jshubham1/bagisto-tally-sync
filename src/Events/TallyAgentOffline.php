<?php

namespace OpenTally\BagistoTallySync\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TallyAgentOffline
{
    use Dispatchable, SerializesModels;

    /**
     * Create a new event instance.
     */
    public function __construct(
        public readonly int $agentId,
        public readonly string $agentName,
        public readonly ?string $lastHeartbeatAt = null,
    ) {}
}
