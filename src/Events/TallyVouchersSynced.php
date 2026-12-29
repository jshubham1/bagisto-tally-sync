<?php

namespace OpenTally\BagistoTallySync\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TallyVouchersSynced
{
    use Dispatchable, SerializesModels;

    /**
     * Create a new event instance.
     *
     * @param  array<int, string>  $voucherGuids
     * @param  array<int, string>  $receiptPartyGuids
     */
    public function __construct(
        public readonly int $companyId,
        public readonly int $vouchersUpserted,
        public readonly array $voucherGuids = [],
        public readonly array $receiptPartyGuids = [],
    ) {}
}
