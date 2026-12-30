<?php

namespace OpenTally\BagistoTallySync\Services;

use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Jobs\DispatchVoucherAlertsJob;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallySyncRun;
use OpenTally\BagistoTallySync\Support\InputNormalizer;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;

class VouchersIngestService
{
    /**
     * Maximum child rows inserted per bulk SQL statement to stay well below PostgreSQL's 65,535 bind limit.
     *
     * @var int
     */
    protected const CHILD_INSERT_CHUNK_SIZE = 500;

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
     * Upsert vouchers, resolve master GUIDs and GST rates, and bulk-replace child rows in the transaction.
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

        $companyId = (int) $company->id;

        $isNonGstBook = $company->isNonGstBook();

        $ledgerGuidByName = $this->loadLedgerGuidMap($companyId);

        $stockItemByName = $this->loadStockItemMap($companyId);

        $uniqueVouchersByGuid = [];

        foreach ($vouchers as $voucher) {
            $uniqueVouchersByGuid[(string) $voucher['tally_guid']] = $voucher;
        }

        $voucherRows = [];

        $voucherGuids = [];

        $voucherTaxTotalByGuid = [];

        $receiptPartyGuids = [];

        foreach ($uniqueVouchersByGuid as $guid => $voucher) {
            $voucherGuids[] = $guid;

            $parentType = InputNormalizer::nullableString($voucher['voucher_type_parent'] ?? null, 40) ?? 'other';

            $partyName = InputNormalizer::nullableString(
                $voucher['party_name'] ?? $voucher['party_ledger_name'] ?? null,
                255
            );

            $partyLedgerGuid = InputNormalizer::nullableString($voucher['party_ledger_guid'] ?? null, 64);

            if (
                $partyLedgerGuid === null
                && $partyName !== null
            ) {
                $partyLedgerGuid = $ledgerGuidByName[$this->normalizeNameKey($partyName)] ?? null;
            }

            if (
                $parentType === 'receipt'
                && ! (bool) ($voucher['is_cancelled'] ?? false)
                && ! (bool) ($voucher['is_optional'] ?? false)
                && $partyLedgerGuid !== null
            ) {
                $receiptPartyGuids[] = $partyLedgerGuid;
            }

            $taxAmountDecimal = InputNormalizer::amountFromPaiseOrDecimal($voucher, 'tax_amount_paise', 'tax_amount');

            $voucherTaxTotalByGuid[$guid] = abs(PaiseFormatter::fromDecimal($taxAmountDecimal));

            $voucherRows[] = [
                'tally_company_id' => $companyId,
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
                'party_name' => $partyName,
                'party_gstin' => InputNormalizer::nullableString($voucher['party_gstin'] ?? null, 20),
                'place_of_supply' => InputNormalizer::nullableString($voucher['place_of_supply'] ?? null, 80),
                'cost_centre_name' => InputNormalizer::nullableString($voucher['cost_centre_name'] ?? null, 128),
                'total_amount' => InputNormalizer::amountFromPaiseOrDecimal($voucher, 'total_amount_paise', 'total_amount'),
                'taxable_amount' => InputNormalizer::amountFromPaiseOrDecimal($voucher, 'taxable_amount_paise', 'taxable_amount'),
                'tax_amount' => $taxAmountDecimal,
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

        foreach (array_chunk($voucherRows, self::CHILD_INSERT_CHUNK_SIZE) as $voucherChunk) {
            DB::table('tally_vouchers')->upsert(
                $voucherChunk,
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
        }

        $voucherIdByGuid = DB::table('tally_vouchers')
            ->where('tally_company_id', $companyId)
            ->whereIn('tally_guid', $voucherGuids)
            ->pluck('id', 'tally_guid')
            ->all();

        $voucherIds = array_values(array_map('intval', $voucherIdByGuid));

        $deletedLineRows = 0;

        $deletedEntryRows = 0;

        if ($voucherIds !== []) {
            $deletedLineRows = DB::table('tally_voucher_lines')
                ->whereIn('tally_voucher_id', $voucherIds)
                ->delete();

            $deletedEntryRows = DB::table('tally_voucher_ledger_entries')
                ->whereIn('tally_voucher_id', $voucherIds)
                ->delete();
        }

        $lineRows = [];

        $ledgerEntryRows = [];

        foreach ($uniqueVouchersByGuid as $guid => $voucher) {
            if (! isset($voucherIdByGuid[$guid])) {
                continue;
            }

            $voucherId = (int) $voucherIdByGuid[$guid];

            $voucherTaxTotalPaise = (int) ($voucherTaxTotalByGuid[$guid] ?? 0);

            $lines = is_array($voucher['lines'] ?? null)
                ? array_values($voucher['lines'])
                : (is_array($voucher['inventory_entries'] ?? null) ? array_values($voucher['inventory_entries']) : []);

            $voucherLineRows = [];

            foreach ($lines as $index => $line) {
                $lineIndex = (int) ($line['line_index'] ?? $index);

                $stockItemName = mb_substr((string) ($line['stock_item_name'] ?? ''), 0, 255);

                $stockMaster = $stockItemName !== ''
                    ? ($stockItemByName[$this->normalizeNameKey($stockItemName)] ?? null)
                    : null;

                $stockItemGuid = InputNormalizer::nullableString($line['stock_item_guid'] ?? null, 64);

                if (
                    $stockItemGuid === null
                    && $stockMaster !== null
                ) {
                    $stockItemGuid = $stockMaster['guid'];
                }

                $hsnCode = InputNormalizer::nullableString($line['hsn_code'] ?? null, 20);

                if (
                    $hsnCode === null
                    && $stockMaster !== null
                ) {
                    $hsnCode = $stockMaster['hsn'];
                }

                $gstRateValue = (float) ($line['gst_rate'] ?? 0);

                if (
                    $gstRateValue <= 0.0
                    && ! $isNonGstBook
                    && $voucherTaxTotalPaise > 0
                    && $stockMaster !== null
                    && $stockMaster['gst_rate'] > 0.0
                ) {
                    $gstRateValue = $stockMaster['gst_rate'];
                }

                $voucherLineRows[$lineIndex] = [
                    'tally_company_id' => $companyId,
                    'tally_voucher_id' => $voucherId,
                    'line_index' => $lineIndex,
                    'stock_item_guid' => $stockItemGuid,
                    'stock_item_name' => $stockItemName,
                    'sku_part_no' => InputNormalizer::nullableString($line['sku_part_no'] ?? null, 128),
                    'godown_name' => InputNormalizer::nullableString($line['godown_name'] ?? null, 191),
                    'batch_name' => InputNormalizer::nullableString($line['batch_name'] ?? null, 128),
                    'unit' => InputNormalizer::nullableString($line['unit'] ?? null, 40),
                    'hsn_code' => $hsnCode,
                    'accounting_ledger_name' => InputNormalizer::nullableString($line['accounting_ledger_name'] ?? null, 255),
                    'actual_qty' => InputNormalizer::nullableDecimal($line['actual_qty'] ?? 0, 4) ?? '0.0000',
                    'billed_qty' => InputNormalizer::nullableDecimal($line['billed_qty'] ?? 0, 4) ?? '0.0000',
                    'rate' => InputNormalizer::nullableDecimal($line['rate'] ?? 0, 4) ?? '0.0000',
                    'discount_pct' => InputNormalizer::nullableDecimal($line['discount_pct'] ?? 0, 2) ?? '0.00',
                    'gst_rate' => InputNormalizer::nullableDecimal($gstRateValue, 2) ?? '0.00',
                    'amount' => InputNormalizer::amountFromPaiseOrDecimal($line, 'amount_paise', 'amount'),
                    'is_debit' => (bool) ($line['is_debit'] ?? false),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach ($voucherLineRows as $lineRow) {
                $lineRows[] = $lineRow;
            }

            $entries = is_array($voucher['ledger_entries'] ?? null)
                ? array_values($voucher['ledger_entries'])
                : [];

            $voucherEntryRows = [];

            foreach ($entries as $index => $entry) {
                $entryIndex = (int) ($entry['entry_index'] ?? $index);

                $ledgerName = mb_substr((string) ($entry['ledger_name'] ?? ''), 0, 255);

                $ledgerGuid = InputNormalizer::nullableString($entry['ledger_guid'] ?? null, 64);

                if (
                    $ledgerGuid === null
                    && trim($ledgerName) !== ''
                ) {
                    $ledgerGuid = $ledgerGuidByName[$this->normalizeNameKey($ledgerName)] ?? null;
                }

                $voucherEntryRows[$entryIndex] = [
                    'tally_company_id' => $companyId,
                    'tally_voucher_id' => $voucherId,
                    'entry_index' => $entryIndex,
                    'ledger_guid' => $ledgerGuid,
                    'ledger_name' => $ledgerName,
                    'is_party_ledger' => (bool) ($entry['is_party_ledger'] ?? false),
                    'is_debit' => (bool) ($entry['is_debit'] ?? false),
                    'signed_amount' => InputNormalizer::amountFromPaiseOrDecimal($entry, 'signed_amount_paise', 'signed_amount'),
                    'bill_allocations_json' => isset($entry['bill_allocations']) ? json_encode($entry['bill_allocations']) : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach ($voucherEntryRows as $entryRow) {
                $ledgerEntryRows[] = $entryRow;
            }
        }

        foreach (array_chunk($lineRows, self::CHILD_INSERT_CHUNK_SIZE) as $lineChunk) {
            DB::table('tally_voucher_lines')->insert($lineChunk);
        }

        foreach (array_chunk($ledgerEntryRows, self::CHILD_INSERT_CHUNK_SIZE) as $entryChunk) {
            DB::table('tally_voucher_ledger_entries')->insert($entryChunk);
        }

        $prunedRows = max(0, $deletedLineRows - count($lineRows))
            + max(0, $deletedEntryRows - count($ledgerEntryRows));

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

    /**
     * Pre-load active company ledger GUIDs keyed by normalized lowercase ledger name.
     *
     * @return array<string, string>
     */
    protected function loadLedgerGuidMap(int $companyId): array
    {
        $rows = DB::table('tally_ledgers')
            ->select(['name', 'tally_guid'])
            ->where('tally_company_id', $companyId)
            ->whereNull('deleted_in_tally_at')
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $key = $this->normalizeNameKey((string) $row->name);

            if ($key === '') {
                continue;
            }

            $map[$key] = (string) $row->tally_guid;
        }

        return $map;
    }

    /**
     * Pre-load active company stock item GUID, HSN code, and GST rate keyed by normalized name.
     *
     * @return array<string, array{guid: string, hsn: string|null, gst_rate: float}>
     */
    protected function loadStockItemMap(int $companyId): array
    {
        $rows = DB::table('tally_stock_items')
            ->select(['name', 'tally_guid', 'hsn_code', 'gst_rate'])
            ->where('tally_company_id', $companyId)
            ->whereNull('deleted_in_tally_at')
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $key = $this->normalizeNameKey((string) $row->name);

            if ($key === '') {
                continue;
            }

            $map[$key] = [
                'guid' => (string) $row->tally_guid,
                'hsn' => InputNormalizer::nullableString($row->hsn_code, 20),
                'gst_rate' => $row->gst_rate !== null ? (float) $row->gst_rate : 0.0,
            ];
        }

        return $map;
    }

    /**
     * Normalize a Tally master name into a case-folded trimmed lookup key.
     */
    protected function normalizeNameKey(string $name): string
    {
        return mb_strtolower(trim($name));
    }
}
