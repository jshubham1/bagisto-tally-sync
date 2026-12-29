<?php

namespace OpenTally\BagistoTallySync\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use OpenTally\BagistoTallySync\Contracts\TallyNotifierContract;
use OpenTally\BagistoTallySync\Events\TallyVouchersSynced;

class DispatchVoucherAlertsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     *
     * @param  array<int, string>  $voucherGuids
     * @param  array<int, string>  $receiptPartyGuids
     */
    public function __construct(
        public readonly int $companyId,
        public readonly int $vouchersUpserted,
        public readonly array $voucherGuids = [],
        public readonly array $receiptPartyGuids = [],
    ) {
        $this->onQueue((string) config('tally-sync.queue', 'default'));
    }

    /**
     * Dispatch the synced vouchers event and emit receipt arrival alerts when present.
     */
    public function handle(TallyNotifierContract $notifier): void
    {
        TallyVouchersSynced::dispatch(
            $this->companyId,
            $this->vouchersUpserted,
            $this->voucherGuids,
            $this->receiptPartyGuids,
        );

        if ($this->receiptPartyGuids !== []) {
            $notifier->sendAlert([
                'event' => 'receipts_synced',
                'company_id' => $this->companyId,
                'receipt_party_guids' => $this->receiptPartyGuids,
                'vouchers_upserted' => $this->vouchersUpserted,
            ]);
        }
    }
}
