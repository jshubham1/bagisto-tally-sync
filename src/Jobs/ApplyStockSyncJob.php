<?php

namespace OpenTally\BagistoTallySync\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Services\StockSyncService;

class ApplyStockSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     *
     * @param  array<int, string>  $updatedItemGuids
     */
    public function __construct(
        public readonly int $companyId,
        public readonly array $updatedItemGuids = [],
    ) {
        $this->onQueue((string) config('tally-sync.queue', 'default'));
    }

    /**
     * Execute opt-in catalog stock, HSN/GST, and price synchronization for the synced company.
     */
    public function handle(
        StockSyncService $stockSyncService,
        TallyCompanyRepository $companyRepository,
    ): void {
        $company = $companyRepository->find($this->companyId);

        if (! $company instanceof TallyCompany) {
            return;
        }

        $stockSyncService->syncCompany($company, $this->updatedItemGuids, false);
    }
}
