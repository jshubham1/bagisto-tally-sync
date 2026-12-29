<?php

namespace OpenTally\BagistoTallySync\Services;

use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallySyncRun;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class ReconciliationService
{
    /**
     * Create a new service instance.
     */
    public function __construct(
        protected IngestCoordinatorService $coordinator,
        protected TallyCompanyRepository $companyRepository,
    ) {}

    /**
     * Synchronously apply soft-deletes and Automatic voucher-number shift patches.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function reconcile(
        TallyAgent $agent,
        int $companyId,
        string $idempotencyKey,
        string $payloadHash,
        array $payload,
    ): array {
        return $this->coordinator->execute(
            $agent,
            $companyId,
            'reconcile',
            $idempotencyKey,
            $payloadHash,
            [
                'sync_batch_id' => $payload['sync_batch_id'] ?? null,
                'chunk_index' => $payload['chunk_index'] ?? 0,
                'total_chunks' => $payload['total_chunks'] ?? 1,
            ],
            function (TallyCompany $company, TallySyncRun $syncRun, bool $batchWillComplete) use ($payload): array {
                return $this->applyReconciliation($company, $payload);
            }
        );
    }

    /**
     * Apply tombstone soft-deletes, voucher number patches, and optional cursor resets.
     *
     * @param  array<string, mixed>  $payload
     * @return array{rows_received: int, rows_upserted: int, rows_deleted: int, extra: array<string, mixed>}
     */
    protected function applyReconciliation(TallyCompany $company, array $payload): array
    {
        $now = now();

        $rowsReceived = 0;

        $rowsUpdated = 0;

        $rowsDeleted = 0;

        $tombstoneTables = [
            'deleted_voucher_guids' => 'tally_vouchers',
            'deleted_stock_item_guids' => 'tally_stock_items',
            'deleted_ledger_guids' => 'tally_ledgers',
            'deleted_stock_group_guids' => 'tally_stock_groups',
            'deleted_godown_guids' => 'tally_godowns',
        ];

        foreach ($tombstoneTables as $field => $table) {
            $guids = is_array($payload[$field] ?? null) ? array_values(array_unique($payload[$field])) : [];

            if ($guids === []) {
                continue;
            }

            $rowsReceived += count($guids);

            $rowsDeleted += DB::table($table)
                ->where('tally_company_id', $company->id)
                ->whereIn('tally_guid', $guids)
                ->whereNull('deleted_in_tally_at')
                ->update([
                    'deleted_in_tally_at' => $now,
                    'updated_at' => $now,
                ]);
        }

        $numberPatches = is_array($payload['voucher_number_patches'] ?? null)
            ? $payload['voucher_number_patches']
            : [];

        $patchedVoucherNumbers = 0;

        foreach ($numberPatches as $patch) {
            $guid = InputNormalizer::nullableString($patch['tally_guid'] ?? null, 64);

            if ($guid === null) {
                continue;
            }

            $rowsReceived++;

            $update = [
                'voucher_number' => InputNormalizer::nullableString($patch['voucher_number'] ?? null, 80),
                'updated_at' => $now,
            ];

            if (
                array_key_exists('alter_id', $patch)
                && $patch['alter_id'] !== null
                && $patch['alter_id'] !== ''
            ) {
                $update['alter_id'] = (int) $patch['alter_id'];
            }

            $affected = DB::table('tally_vouchers')
                ->where('tally_company_id', $company->id)
                ->where('tally_guid', $guid)
                ->update($update);

            $patchedVoucherNumbers += $affected;

            $rowsUpdated += $affected;
        }

        $companyUpdate = [
            'last_reconciled_at' => $now,
        ];

        if ((bool) ($payload['reset_cursors'] ?? false)) {
            $companyUpdate['last_master_alter_id'] = 0;

            $companyUpdate['last_voucher_alter_id'] = 0;
        }

        $this->companyRepository->update($companyUpdate, $company->id);

        return [
            'rows_received' => $rowsReceived,
            'rows_upserted' => $rowsUpdated,
            'rows_deleted' => $rowsDeleted,
            'extra' => [
                'patched_voucher_numbers' => $patchedVoucherNumbers,
            ],
        ];
    }
}
