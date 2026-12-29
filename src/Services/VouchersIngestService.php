<?php

namespace OpenTally\BagistoTallySync\Services;

use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Jobs\DispatchVoucherAlertsJob;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallySyncRun;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class VouchersIngestService
{
    /**
     * Create a new service instance.
     */
    public function __construct(
        protected IngestCoordinatorService $coordinator,
    ) {}

    /**
     * Synchronously ingest voucher batches, upsert children, and prune trailing edited rows.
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
        return $this->coordinator->execute(
            $agent,
            $companyId,
            'vouchers',
            $idempotencyKey,
            $payloadHash,
            [
                'sync_batch_id' => $payload['sync_batch_id'] ?? null,
                'chunk_index' => $payload['chunk_index'] ?? 0,
                'total_chunks' => $payload['total_chunks'] ?? 1,
                'alter_id_from' => $payload['alter_id_from'] ?? null,
                'alter_id_to' => $payload['alter_id_to'] ?? null,
                'cursor_field' => 'last_voucher_alter_id',
                'reset_cursor' => (bool) ($payload['reset_cursor'] ?? false),
            ],
            function (TallyCompany $company, TallySyncRun $syncRun, bool $batchWillComplete) use ($payload): array {
                return $this->applyVoucherPayload($company, $payload);
            }
        );
    }

    /**
     * Upsert vouchers and child inventory or ledger rows inside the active transaction.
     *
     * @param  array<string, mixed>  $payload
     * @return array{rows_received: int, rows_upserted: int, rows_deleted: int}
     */
    protected function applyVoucherPayload(TallyCompany $company, array $payload): array
    {
        $vouchers = is_array($payload['vouchers'] ?? null) ? $payload['vouchers'] : [];

        if ($vouchers === []) {
            return [
                'rows_received' => 0,
                'rows_upserted' => 0,
                'rows_deleted' => 0,
            ];
        }

        $now = now();

        $voucherRows = [];

        $voucherGuids = [];

        $receiptPartyGuids = [];

        foreach ($vouchers as $voucher) {
            $guid = (string) $voucher['tally_guid'];

            $voucherGuids[] = $guid;

            $parentType = InputNormalizer::nullableString($voucher['voucher_type_parent'] ?? null, 40) ?? 'other';

            $partyLedgerGuid = InputNormalizer::nullableString($voucher['party_ledger_guid'] ?? null, 64);

            if (
                $parentType === 'receipt'
                && ! (bool) ($voucher['is_cancelled'] ?? false)
                && ! (bool) ($voucher['is_optional'] ?? false)
                && $partyLedgerGuid !== null
            ) {
                $receiptPartyGuids[] = $partyLedgerGuid;
            }

            $voucherRows[] = [
                'tally_company_id' => $company->id,
                'tally_guid' => $guid,
                'master_id' => InputNormalizer::nullableInt($voucher['master_id'] ?? null),
                'alter_id' => (int) ($voucher['alter_id'] ?? 0),
                'remote_id' => InputNormalizer::nullableString($voucher['remote_id'] ?? null, 128),
                'voucher_type' => mb_substr((string) $voucher['voucher_type'], 0, 80),
                'voucher_type_parent' => $parentType,
                'voucher_number' => InputNormalizer::nullableString($voucher['voucher_number'] ?? null, 80),
                'voucher_date' => InputNormalizer::nullableDate($voucher['voucher_date']),
                'effective_date' => InputNormalizer::nullableDate($voucher['effective_date'] ?? null),
                'reference_date' => InputNormalizer::nullableDate($voucher['reference_date'] ?? null),
                'reference_no' => InputNormalizer::nullableString($voucher['reference_no'] ?? null, 128),
                'party_ledger_guid' => $partyLedgerGuid,
                'party_name' => InputNormalizer::nullableString($voucher['party_name'] ?? null, 255),
                'party_gstin' => InputNormalizer::nullableString($voucher['party_gstin'] ?? null, 20),
                'place_of_supply' => InputNormalizer::nullableString($voucher['place_of_supply'] ?? null, 80),
                'cost_centre_name' => InputNormalizer::nullableString($voucher['cost_centre_name'] ?? null, 128),
                'total_amount' => InputNormalizer::amountFromPaiseOrDecimal($voucher, 'total_amount_paise', 'total_amount'),
                'taxable_amount' => InputNormalizer::amountFromPaiseOrDecimal($voucher, 'taxable_amount_paise', 'taxable_amount'),
                'tax_amount' => InputNormalizer::amountFromPaiseOrDecimal($voucher, 'tax_amount_paise', 'tax_amount'),
                'narration' => InputNormalizer::nullableString($voucher['narration'] ?? null),
                'is_invoice' => (bool) ($voucher['is_invoice'] ?? false),
                'is_cancelled' => (bool) ($voucher['is_cancelled'] ?? false),
                'is_optional' => (bool) ($voucher['is_optional'] ?? false),
                'is_post_dated' => (bool) ($voucher['is_post_dated'] ?? false),
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'payload_hash' => InputNormalizer::nullableString($voucher['payload_hash'] ?? null, 64),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('tally_vouchers')->upsert(
            $voucherRows,
            ['tally_company_id', 'tally_guid'],
            [
                'master_id',
                'alter_id',
                'remote_id',
                'voucher_type',
                'voucher_type_parent',
                'voucher_number',
                'voucher_date',
                'effective_date',
                'reference_date',
                'reference_no',
                'party_ledger_guid',
                'party_name',
                'party_gstin',
                'place_of_supply',
                'cost_centre_name',
                'total_amount',
                'taxable_amount',
                'tax_amount',
                'narration',
                'is_invoice',
                'is_cancelled',
                'is_optional',
                'is_post_dated',
                'deleted_in_tally_at',
                'synced_at',
                'payload_hash',
                'updated_at',
            ]
        );

        $voucherIdByGuid = DB::table('tally_vouchers')
            ->where('tally_company_id', $company->id)
            ->whereIn('tally_guid', array_values(array_unique($voucherGuids)))
            ->pluck('id', 'tally_guid')
            ->all();

        $lineRows = [];

        $ledgerEntryRows = [];

        $prunedRows = 0;

        foreach ($vouchers as $voucher) {
            $guid = (string) $voucher['tally_guid'];

            if (! isset($voucherIdByGuid[$guid])) {
                continue;
            }

            $voucherId = (int) $voucherIdByGuid[$guid];

            $lines = is_array($voucher['lines'] ?? null)
                ? array_values($voucher['lines'])
                : (is_array($voucher['inventory_entries'] ?? null) ? array_values($voucher['inventory_entries']) : []);

            foreach ($lines as $index => $line) {
                $lineRows[] = [
                    'tally_company_id' => $company->id,
                    'tally_voucher_id' => $voucherId,
                    'line_index' => (int) ($line['line_index'] ?? $index),
                    'stock_item_guid' => InputNormalizer::nullableString($line['stock_item_guid'] ?? null, 64),
                    'stock_item_name' => mb_substr((string) ($line['stock_item_name'] ?? ''), 0, 255),
                    'sku_part_no' => InputNormalizer::nullableString($line['sku_part_no'] ?? null, 128),
                    'godown_name' => InputNormalizer::nullableString($line['godown_name'] ?? null, 191),
                    'batch_name' => InputNormalizer::nullableString($line['batch_name'] ?? null, 128),
                    'unit' => InputNormalizer::nullableString($line['unit'] ?? null, 40),
                    'hsn_code' => InputNormalizer::nullableString($line['hsn_code'] ?? null, 20),
                    'accounting_ledger_name' => InputNormalizer::nullableString($line['accounting_ledger_name'] ?? null, 255),
                    'actual_qty' => InputNormalizer::nullableDecimal($line['actual_qty'] ?? 0, 4) ?? '0.0000',
                    'billed_qty' => InputNormalizer::nullableDecimal($line['billed_qty'] ?? 0, 4) ?? '0.0000',
                    'rate' => InputNormalizer::nullableDecimal($line['rate'] ?? 0, 4) ?? '0.0000',
                    'discount_pct' => InputNormalizer::nullableDecimal($line['discount_pct'] ?? 0, 2) ?? '0.00',
                    'gst_rate' => InputNormalizer::nullableDecimal($line['gst_rate'] ?? 0, 2) ?? '0.00',
                    'amount' => InputNormalizer::amountFromPaiseOrDecimal($line, 'amount_paise', 'amount'),
                    'is_debit' => (bool) ($line['is_debit'] ?? false),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $prunedRows += DB::table('tally_voucher_lines')
                ->where('tally_voucher_id', $voucherId)
                ->where('line_index', '>=', count($lines))
                ->delete();

            $entries = is_array($voucher['ledger_entries'] ?? null)
                ? array_values($voucher['ledger_entries'])
                : [];

            foreach ($entries as $index => $entry) {
                $ledgerEntryRows[] = [
                    'tally_company_id' => $company->id,
                    'tally_voucher_id' => $voucherId,
                    'entry_index' => (int) ($entry['entry_index'] ?? $index),
                    'ledger_guid' => InputNormalizer::nullableString($entry['ledger_guid'] ?? null, 64),
                    'ledger_name' => mb_substr((string) ($entry['ledger_name'] ?? ''), 0, 255),
                    'is_party_ledger' => (bool) ($entry['is_party_ledger'] ?? false),
                    'is_debit' => (bool) ($entry['is_debit'] ?? false),
                    'signed_amount' => InputNormalizer::amountFromPaiseOrDecimal($entry, 'signed_amount_paise', 'signed_amount'),
                    'bill_allocations_json' => isset($entry['bill_allocations']) ? json_encode($entry['bill_allocations']) : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $prunedRows += DB::table('tally_voucher_ledger_entries')
                ->where('tally_voucher_id', $voucherId)
                ->where('entry_index', '>=', count($entries))
                ->delete();
        }

        if ($lineRows !== []) {
            DB::table('tally_voucher_lines')->upsert(
                $lineRows,
                ['tally_voucher_id', 'line_index'],
                [
                    'stock_item_guid',
                    'stock_item_name',
                    'sku_part_no',
                    'godown_name',
                    'batch_name',
                    'unit',
                    'hsn_code',
                    'accounting_ledger_name',
                    'actual_qty',
                    'billed_qty',
                    'rate',
                    'discount_pct',
                    'gst_rate',
                    'amount',
                    'is_debit',
                    'updated_at',
                ]
            );
        }

        if ($ledgerEntryRows !== []) {
            DB::table('tally_voucher_ledger_entries')->upsert(
                $ledgerEntryRows,
                ['tally_voucher_id', 'entry_index'],
                [
                    'ledger_guid',
                    'ledger_name',
                    'is_party_ledger',
                    'is_debit',
                    'signed_amount',
                    'bill_allocations_json',
                    'updated_at',
                ]
            );
        }

        $companyId = (int) $company->id;

        $upsertedCount = count($voucherRows);

        $uniqueVoucherGuids = array_values(array_unique($voucherGuids));

        $uniqueReceiptPartyGuids = array_values(array_unique($receiptPartyGuids));

        DB::afterCommit(static function () use ($companyId, $upsertedCount, $uniqueVoucherGuids, $uniqueReceiptPartyGuids): void {
            DispatchVoucherAlertsJob::dispatch(
                $companyId,
                $upsertedCount,
                $uniqueVoucherGuids,
                $uniqueReceiptPartyGuids
            );
        });

        return [
            'rows_received' => count($vouchers),
            'rows_upserted' => $upsertedCount,
            'rows_deleted' => $prunedRows,
        ];
    }
}
