<?php

namespace OpenTally\BagistoTallySync\Services;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Exceptions\IngestException;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallySyncRun;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallySyncRunRepository;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class IngestCoordinatorService
{
    /**
     * Create a new service instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallySyncRunRepository $syncRunRepository,
    ) {}

    /**
     * Execute a synchronous transactional ingest chunk under a per-company cache lock.
     *
     * @param  array<string, mixed>  $meta
     * @param  Closure(TallyCompany, TallySyncRun, bool): array{rows_received: int, rows_upserted: int, rows_deleted: int, extra?: array<string, mixed>}  $callback
     * @return array<string, mixed>
     */
    public function execute(
        TallyAgent $agent,
        int $companyId,
        string $runType,
        string $idempotencyKey,
        string $payloadHash,
        array $meta,
        Closure $callback,
    ): array {
        $company = $this->companyRepository->findForAgent($companyId, (int) $agent->id);

        if (! $company) {
            throw new IngestException(
                'company_forbidden',
                trans('tally_sync::app.api.company-forbidden'),
                403
            );
        }

        $lockSeconds = (int) config('tally-sync.security.company_lock_seconds', 45);

        $lock = Cache::lock("tally-sync:company:{$company->id}", $lockSeconds);

        try {
            return $lock->block(10, function () use (
                $agent,
                $company,
                $runType,
                $idempotencyKey,
                $payloadHash,
                $meta,
                $callback
            ): array {
                return $this->runTransactionalChunk(
                    $agent,
                    $company,
                    $runType,
                    $idempotencyKey,
                    $payloadHash,
                    $meta,
                    $callback
                );
            });
        } catch (LockTimeoutException) {
            throw new IngestException(
                'company_lock_busy',
                trans('tally_sync::app.api.lock-busy'),
                423
            );
        }
    }

    /**
     * Execute idempotency validation, domain upsert callback, and chunk-complete watermark commit.
     *
     * @param  array<string, mixed>  $meta
     * @param  Closure(TallyCompany, TallySyncRun, bool): array{rows_received: int, rows_upserted: int, rows_deleted: int, extra?: array<string, mixed>}  $callback
     * @return array<string, mixed>
     */
    protected function runTransactionalChunk(
        TallyAgent $agent,
        TallyCompany $company,
        string $runType,
        string $idempotencyKey,
        string $payloadHash,
        array $meta,
        Closure $callback,
    ): array {
        $startedAt = microtime(true);

        $syncBatchId = InputNormalizer::nullableString($meta['sync_batch_id'] ?? null, 64) ?? $idempotencyKey;

        $chunkIndex = max(0, (int) ($meta['chunk_index'] ?? 0));

        $totalChunks = max(1, (int) ($meta['total_chunks'] ?? 1));

        $alterIdFrom = InputNormalizer::nullableInt($meta['alter_id_from'] ?? null);

        $alterIdTo = InputNormalizer::nullableInt($meta['alter_id_to'] ?? null);

        $cursorField = $meta['cursor_field'] ?? null;

        $resetCursor = (bool) ($meta['reset_cursor'] ?? false);

        return DB::transaction(function () use (
            $agent,
            $company,
            $runType,
            $idempotencyKey,
            $payloadHash,
            $syncBatchId,
            $chunkIndex,
            $totalChunks,
            $alterIdFrom,
            $alterIdTo,
            $cursorField,
            $resetCursor,
            $startedAt,
            $callback
        ): array {
            /** @var TallyCompany $lockedCompany */
            $lockedCompany = $this->companyRepository->findOrFail($company->id);

            $existing = $this->syncRunRepository->findByIdempotencyKey($idempotencyKey);

            if ($existing) {
                if (! hash_equals((string) $existing->payload_hash, $payloadHash)) {
                    throw new IngestException(
                        'idempotency_conflict',
                        trans('tally_sync::app.api.idempotency-conflict'),
                        409
                    );
                }

                if ($existing->status === 'completed') {
                    $existingMissing = $this->missingChunks(
                        (int) $lockedCompany->id,
                        (string) $existing->sync_batch_id,
                        (int) $existing->total_chunks
                    );

                    return [
                        'status' => 'ok',
                        'idempotent_replay' => true,
                        'sync_run_id' => (int) $existing->id,
                        'sync_batch_id' => $existing->sync_batch_id,
                        'rows_received' => (int) $existing->rows_received,
                        'rows_upserted' => (int) $existing->rows_upserted,
                        'rows_deleted' => (int) $existing->rows_deleted,
                        'batch_complete' => $existingMissing === [],
                        'missing_chunks' => $existingMissing,
                        'cursor_advanced' => false,
                        'last_master_alter_id' => (int) $lockedCompany->last_master_alter_id,
                        'last_voucher_alter_id' => (int) $lockedCompany->last_voucher_alter_id,
                    ];
                }
            }

            $now = now();

            if ($existing) {
                /** @var TallySyncRun $syncRun */
                $syncRun = $this->syncRunRepository->update([
                    'status' => 'processing',
                    'started_at' => $now,
                    'error_summary' => null,
                ], $existing->id);
            } else {
                /** @var TallySyncRun $syncRun */
                $syncRun = $this->syncRunRepository->create([
                    'tally_company_id' => $lockedCompany->id,
                    'tally_agent_id' => $agent->id,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'sync_batch_id' => $syncBatchId,
                    'chunk_index' => $chunkIndex,
                    'total_chunks' => $totalChunks,
                    'run_type' => $runType,
                    'status' => 'processing',
                    'alter_id_from' => $alterIdFrom,
                    'alter_id_to' => $alterIdTo,
                    'started_at' => $now,
                ]);
            }

            $batchWillComplete = $this->missingChunksWithCurrent(
                (int) $lockedCompany->id,
                $syncBatchId,
                $chunkIndex,
                $totalChunks
            ) === [];

            $outcome = $callback($lockedCompany, $syncRun, $batchWillComplete);

            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

            $this->syncRunRepository->update([
                'status' => 'completed',
                'rows_received' => (int) ($outcome['rows_received'] ?? 0),
                'rows_upserted' => (int) ($outcome['rows_upserted'] ?? 0),
                'rows_deleted' => (int) ($outcome['rows_deleted'] ?? 0),
                'duration_ms' => $durationMs,
                'finished_at' => now(),
            ], $syncRun->id);

            $missingChunks = $this->missingChunks((int) $lockedCompany->id, $syncBatchId, $totalChunks);

            $batchComplete = $missingChunks === [];

            $cursorAdvanced = false;

            $companyUpdate = [
                'last_synced_at' => now(),
            ];

            $effectiveAlterIdTo = $alterIdTo;

            if (
                $batchComplete
                && $effectiveAlterIdTo === null
                && is_string($cursorField)
            ) {
                $maxBatchAlterId = DB::table('tally_sync_runs')
                    ->where('tally_company_id', $lockedCompany->id)
                    ->where('sync_batch_id', $syncBatchId)
                    ->where('status', 'completed')
                    ->max('alter_id_to');

                $effectiveAlterIdTo = $maxBatchAlterId !== null ? (int) $maxBatchAlterId : null;
            }

            if (
                $batchComplete
                && is_string($cursorField)
                && $effectiveAlterIdTo !== null
            ) {
                $currentCursor = (int) $lockedCompany->getAttribute($cursorField);

                if (
                    $resetCursor
                    || $effectiveAlterIdTo > $currentCursor
                ) {
                    $companyUpdate[$cursorField] = $effectiveAlterIdTo;

                    $cursorAdvanced = true;
                }
            }

            /** @var TallyCompany $updatedCompany */
            $updatedCompany = $this->companyRepository->update($companyUpdate, $lockedCompany->id);

            $response = [
                'status' => 'ok',
                'idempotent_replay' => false,
                'sync_run_id' => (int) $syncRun->id,
                'sync_batch_id' => $syncBatchId,
                'rows_received' => (int) ($outcome['rows_received'] ?? 0),
                'rows_upserted' => (int) ($outcome['rows_upserted'] ?? 0),
                'rows_deleted' => (int) ($outcome['rows_deleted'] ?? 0),
                'batch_complete' => $batchComplete,
                'missing_chunks' => $missingChunks,
                'cursor_advanced' => $cursorAdvanced,
                'last_master_alter_id' => (int) $updatedCompany->last_master_alter_id,
                'last_voucher_alter_id' => (int) $updatedCompany->last_voucher_alter_id,
            ];

            if (
                isset($outcome['extra'])
                && is_array($outcome['extra'])
            ) {
                $response = array_merge($response, $outcome['extra']);
            }

            return $response;
        });
    }

    /**
     * Determine which chunk indices in 0..totalChunks-1 remain incomplete for a batch.
     *
     * @return array<int, int>
     */
    protected function missingChunks(int $companyId, string $syncBatchId, int $totalChunks): array
    {
        $completed = $this->syncRunRepository->completedChunkIndices($companyId, $syncBatchId);

        $expected = range(0, max(0, $totalChunks - 1));

        return array_values(array_diff($expected, $completed));
    }

    /**
     * Determine which chunk indices would remain incomplete once the current chunk completes.
     *
     * @return array<int, int>
     */
    protected function missingChunksWithCurrent(int $companyId, string $syncBatchId, int $chunkIndex, int $totalChunks): array
    {
        $completed = $this->syncRunRepository->completedChunkIndices($companyId, $syncBatchId);

        $completed[] = $chunkIndex;

        $expected = range(0, max(0, $totalChunks - 1));

        return array_values(array_diff($expected, array_unique($completed)));
    }
}
