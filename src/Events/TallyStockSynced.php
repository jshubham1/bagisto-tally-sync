<?php

namespace OpenTally\BagistoTallySync\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TallyStockSynced
{
    use Dispatchable, SerializesModels;

    /**
     * Create a new event instance.
     *
     * @param  array<int, int>  $affectedProductIds
     * @param  array<int, string>  $updatedItemGuids
     */
    public function __construct(
        public readonly int $companyId,
        public readonly array $affectedProductIds = [],
        public readonly array $updatedItemGuids = [],
    ) {}
}
