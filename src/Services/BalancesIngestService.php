<?php

namespace OpenTally\BagistoTallySync\Services;

use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Jobs\ApplyStockSyncJob;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallySyncRun;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class BalancesIngestService
{
    /**
     * Create a new service instance.
     */
    public function __construct(
        protected IngestCoordinatorService $coordinator,
    ) {}

    /**
     * Synchronously ingest stock balances, ledger balances, and chunked outstanding bill snapshots.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function ingest(
        TallyAgent $agent,
        int $companyId,
        string $idempotencyKey,
        string $payloadHash,
        array $payload,
    ): array {
        $snapshotBatchId = InputNormalizer::nullableString($payload['snapshot_batch_id'] ?? null, 64);

        $syncBatchId = InputNormalizer::nullableString($payload['sync_batch_id'] ?? null, 64)
            ?? $snapshotBatchId
            ?? $idempotencyKey;

        return $this->coordinator->execute(
            $agent,
            $companyId,
            'balances',
            $idempotencyKey,
            $payloadHash,
            [
                'sync_batch_id' => $syncBatchId,
                'chunk_index' => $payload['chunk_index'] ?? 0,
                'total_chunks' => $payload['total_chunks'] ?? 1,
                'alter_id_from' => $payload['alter_id_from'] ?? null,
                'alter_id_to' => $payload['alter_id_to'] ?? null,
            ],
            function (TallyCompany $company, TallySyncRun $syncRun, bool $batchWillComplete) use ($payload, $snapshotBatchId): array {
                return $this->applyBalancesPayload($company, $payload, $snapshotBatchId, $batchWillComplete);
            }
        );
    }

    /**
     * Apply stock balances, ledger balances, and bill snapshot pruning inside the active transaction.
     *
     * @param  array<string, mixed>  $payload
     * @return array{rows_received: int, rows_upserted: int, rows_deleted: int, extra: array<string, mixed>}
     */
    protected function applyBalancesPayload(
        TallyCompany $company,
        array $payload,
        ?string $snapshotBatchId,
        bool $batchWillComplete,
    ): array {
        $now = now();

        $rowsReceived = 0;

        $rowsUpserted = 0;

        $rowsDeleted = 0;

        $stockBalances = is_array($payload['stock_balances'] ?? null) ? $payload['stock_balances'] : [];

        $updatedStockGuids = [];

        foreach ($stockBalances as $balance) {
            $guid = (string) $balance['tally_guid'];

            $update = [
                'closing_qty' => InputNormalizer::nullableDecimal($balance['closing_qty'] ?? 0, 4) ?? '0.0000',
                'closing_rate' => InputNormalizer::nullableDecimal($balance['closing_rate'] ?? 0, 4) ?? '0.0000',
                'closing_qty_display' => InputNormalizer::nullableString($balance['closing_qty_display'] ?? null, 80),
                'closing_value' => InputNormalizer::amountFromPaiseOrDecimal($balance, 'closing_value_paise', 'closing_value'),
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'updated_at' => $now,
            ];

            if (array_key_exists('godown_balances', $balance)) {
                $update['godown_balances_json'] = $balance['godown_balances'] !== null
                    ? json_encode($balance['godown_balances'])
                    : null;
            }

            $affected = DB::table('tally_stock_items')
                ->where('tally_company_id', $company->id)
                ->where('tally_guid', $guid)
                ->update($update);

            $rowsReceived++;

            if ($affected > 0) {
                $rowsUpserted += $affected;

                $updatedStockGuids[] = $guid;
            }
        }

        if ($updatedStockGuids !== []) {
            $companyId = (int) $company->id;

            DB::afterCommit(static function () use ($companyId, $updatedStockGuids): void {
                ApplyStockSyncJob::dispatch($companyId, $updatedStockGuids);
            });
        }

        $ledgerBalances = is_array($payload['ledger_balances'] ?? null) ? $payload['ledger_balances'] : [];

        foreach ($ledgerBalances as $balance) {
            $guid = (string) $balance['tally_guid'];

            $update = [
                'closing_balance' => InputNormalizer::amountFromPaiseOrDecimal($balance, 'closing_balance_paise', 'closing_balance'),
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'updated_at' => $now,
            ];

            if (
                array_key_exists('opening_balance_paise', $balance)
                || array_key_exists('opening_balance', $balance)
            ) {
                $update['opening_balance'] = InputNormalizer::amountFromPaiseOrDecimal($balance, 'opening_balance_paise', 'opening_balance');
            }

            $affected = DB::table('tally_ledgers')
                ->where('tally_company_id', $company->id)
                ->where('tally_guid', $guid)
                ->update($update);

            $rowsReceived++;

            $rowsUpserted += $affected;
        }

        $bills = is_array($payload['bills'] ?? null) ? $payload['bills'] : [];

        if (
            $bills !== []
            && $snapshotBatchId !== null
        ) {
            $billRows = [];

            foreach ($bills as $bill) {
                $ledgerGuid = (string) $bill['ledger_guid'];

                $billType = (string) $bill['bill_type'];

                $billName = mb_substr((string) $bill['bill_name'], 0, 128);

                $billDate = InputNormalizer::nullableDate($bill['bill_date'] ?? null);

                $isAdvance = (bool) ($bill['is_advance'] ?? false);

                $billKeyHash = hash(
                    'sha256',
                    "{$ledgerGuid}|{$billType}|{$billName}|".($billDate ?? '').'|'.($isAdvance ? '1' : '0')
                );

                $billRows[] = [
                    'tally_company_id' => $company->id,
                    'bill_key_hash' => $billKeyHash,
                    'ledger_guid' => $ledgerGuid,
                    'party_name' => mb_substr((string) $bill['party_name'], 0, 255),
                    'party_group' => InputNormalizer::nullableString($bill['party_group'] ?? null, 191),
                    'bill_name' => $billName,
                    'bill_date' => $billDate,
                    'due_date' => InputNormalizer::nullableDate($bill['due_date'] ?? null),
                    'credit_days' => InputNormalizer::nullableInt($bill['credit_days'] ?? null),
                    'bill_type' => $billType,
                    'opening_amount' => InputNormalizer::amountFromPaiseOrDecimal($bill, 'opening_amount_paise', 'opening_amount'),
                    'pending_amount' => InputNormalizer::amountFromPaiseOrDecimal($bill, 'pending_amount_paise', 'pending_amount'),
                    'is_debit' => (bool) ($bill['is_debit'] ?? false),
                    'is_advance' => $isAdvance,
                    'snapshot_batch_id' => $snapshotBatchId,
                    'synced_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::table('tally_outstanding_bills')->upsert(
                $billRows,
                ['tally_company_id', 'bill_key_hash'],
                [
                    'ledger_guid',
                    'party_name',
                    'party_group',
                    'bill_name',
                    'bill_date',
                    'due_date',
                    'credit_days',
                    'bill_type',
                    'opening_amount',
                    'pending_amount',
                    'is_debit',
                    'is_advance',
                    'snapshot_batch_id',
                    'synced_at',
                    'updated_at',
                ]
            );

            $rowsReceived += count($bills);

            $rowsUpserted += count($billRows);
        }

        $isFinalChunk = (bool) ($payload['is_final_chunk'] ?? false);

        $prunedSettledBills = 0;

        if (
            $isFinalChunk
            && $snapshotBatchId !== null
            && $batchWillComplete
        ) {
            $prunedSettledBills = DB::table('tally_outstanding_bills')
                ->where('tally_company_id', $company->id)
                ->where('snapshot_batch_id', '<>', $snapshotBatchId)
                ->delete();

            $rowsDeleted += $prunedSettledBills;
        }

        return [
            'rows_received' => $rowsReceived,
            'rows_upserted' => $rowsUpserted,
            'rows_deleted' => $rowsDeleted,
            'extra' => [
                'pruned_settled_bills' => $prunedSettledBills,
            ],
        ];
    }
}
