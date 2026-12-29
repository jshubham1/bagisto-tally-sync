<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallySyncRun as TallySyncRunContract;
use OpenTally\BagistoTallySync\Models\TallySyncRun;
use Webkul\Core\Eloquent\Repository;

class TallySyncRunRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallySyncRunContract::class;
    }

    /**
     * Find a sync run record by its unique idempotency key.
     */
    public function findByIdempotencyKey(string $idempotencyKey): ?TallySyncRun
    {
        return $this->model
            ->newQuery()
            ->where('idempotency_key', $idempotencyKey)
            ->first();
    }

    /**
     * Return distinct completed chunk indices for a company batch.
     *
     * @return array<int, int>
     */
    public function completedChunkIndices(int $companyId, string $syncBatchId): array
    {
        return $this->model
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->where('sync_batch_id', $syncBatchId)
            ->where('status', 'completed')
            ->distinct()
            ->orderBy('chunk_index')
            ->pluck('chunk_index')
            ->map(fn ($index) => (int) $index)
            ->all();
    }
}
