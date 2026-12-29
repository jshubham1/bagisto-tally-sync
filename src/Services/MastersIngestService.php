<?php

namespace OpenTally\BagistoTallySync\Services;

use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Jobs\ApplyStockSyncJob;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallySyncRun;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class MastersIngestService
{
    /**
     * Create a new service instance.
     */
    public function __construct(
        protected IngestCoordinatorService $coordinator,
        protected TallyCompanyRepository $companyRepository,
    ) {}

    /**
     * Synchronously ingest Tally master entities and commit watermark updates when the batch completes.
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
            'masters',
            $idempotencyKey,
            $payloadHash,
            [
                'sync_batch_id' => $payload['sync_batch_id'] ?? null,
                'chunk_index' => $payload['chunk_index'] ?? 0,
                'total_chunks' => $payload['total_chunks'] ?? 1,
                'alter_id_from' => $payload['alter_id_from'] ?? null,
                'alter_id_to' => $payload['alter_id_to'] ?? null,
                'cursor_field' => 'last_master_alter_id',
                'reset_cursor' => (bool) ($payload['reset_cursor'] ?? false),
            ],
            function (TallyCompany $company, TallySyncRun $syncRun, bool $batchWillComplete) use ($payload): array {
                return $this->applyMasterPayload($company, $payload);
            }
        );
    }

    /**
     * Apply company master metadata and upsert all master mirror tables inside the active transaction.
     *
     * @param  array<string, mixed>  $payload
     * @return array{rows_received: int, rows_upserted: int, rows_deleted: int}
     */
    protected function applyMasterPayload(TallyCompany $company, array $payload): array
    {
        $now = now();

        $rowsReceived = 0;

        $rowsUpserted = 0;

        $companyMetaUpdate = [];

        if (
            isset($payload['units'])
            && is_array($payload['units'])
        ) {
            $companyMetaUpdate['units_json'] = $payload['units'];

            $rowsReceived += count($payload['units']);

            $rowsUpserted += count($payload['units']);
        }

        if (
            isset($payload['voucher_types'])
            && is_array($payload['voucher_types'])
        ) {
            $companyMetaUpdate['voucher_numbering_json'] = $payload['voucher_types'];

            $rowsReceived += count($payload['voucher_types']);

            $rowsUpserted += count($payload['voucher_types']);
        }

        if ($companyMetaUpdate !== []) {
            $this->companyRepository->update($companyMetaUpdate, $company->id);
        }

        $stockGroups = is_array($payload['stock_groups'] ?? null) ? $payload['stock_groups'] : [];

        if ($stockGroups !== []) {
            $rows = $this->mapStockGroups($company->id, $stockGroups, $now);

            DB::table('tally_stock_groups')->upsert(
                $rows,
                ['tally_company_id', 'tally_guid'],
                ['master_id', 'alter_id', 'name', 'parent_name', 'parent_guid', 'hsn_code', 'gst_rate', 'deleted_in_tally_at', 'updated_at']
            );

            $rowsReceived += count($stockGroups);

            $rowsUpserted += count($rows);
        }

        $godowns = is_array($payload['godowns'] ?? null) ? $payload['godowns'] : [];

        if ($godowns !== []) {
            $rows = $this->mapGodowns($company->id, $godowns, $now);

            DB::table('tally_godowns')->upsert(
                $rows,
                ['tally_company_id', 'tally_guid'],
                ['master_id', 'alter_id', 'name', 'parent_name', 'deleted_in_tally_at', 'updated_at']
            );

            $rowsReceived += count($godowns);

            $rowsUpserted += count($rows);
        }

        $stockItems = is_array($payload['stock_items'] ?? null) ? $payload['stock_items'] : [];

        if ($stockItems !== []) {
            $rows = $this->mapStockItems($company->id, $stockItems, $now);

            DB::table('tally_stock_items')->upsert(
                $rows,
                ['tally_company_id', 'tally_guid'],
                [
                    'master_id',
                    'alter_id',
                    'name',
                    'part_no',
                    'stock_group_name',
                    'stock_group_guid',
                    'category_name',
                    'base_unit',
                    'additional_unit',
                    'unit_conversion',
                    'reorder_level',
                    'min_order_qty',
                    'has_batches',
                    'hsn_code',
                    'gst_rate',
                    'gst_taxability',
                    'opening_qty',
                    'closing_qty',
                    'closing_rate',
                    'closing_qty_display',
                    'closing_value',
                    'standard_cost',
                    'standard_price',
                    'aliases_json',
                    'godown_balances_json',
                    'deleted_in_tally_at',
                    'synced_at',
                    'updated_at',
                ]
            );

            $rowsReceived += count($stockItems);

            $rowsUpserted += count($rows);

            $itemGuids = array_values(array_column($rows, 'tally_guid'));

            $companyId = (int) $company->id;

            DB::afterCommit(static function () use ($companyId, $itemGuids): void {
                ApplyStockSyncJob::dispatch($companyId, $itemGuids);
            });
        }

        $ledgers = is_array($payload['ledgers'] ?? null) ? $payload['ledgers'] : [];

        if ($ledgers !== []) {
            $rows = $this->mapLedgers($company->id, $ledgers, $now);

            DB::table('tally_ledgers')->upsert(
                $rows,
                ['tally_company_id', 'tally_guid'],
                [
                    'master_id',
                    'alter_id',
                    'name',
                    'parent_group',
                    'primary_group',
                    'gstin',
                    'gst_reg_type',
                    'pan',
                    'mobile',
                    'phone',
                    'email',
                    'state_name',
                    'pincode',
                    'address_text',
                    'is_billwise_on',
                    'credit_days',
                    'credit_limit',
                    'opening_balance',
                    'closing_balance',
                    'deleted_in_tally_at',
                    'synced_at',
                    'updated_at',
                ]
            );

            $rowsReceived += count($ledgers);

            $rowsUpserted += count($rows);
        }

        return [
            'rows_received' => $rowsReceived,
            'rows_upserted' => $rowsUpserted,
            'rows_deleted' => 0,
        ];
    }

    /**
     * Map incoming stock group records into multi-DB safe upsert rows.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    protected function mapStockGroups(int $companyId, array $items, mixed $now): array
    {
        $rows = [];

        foreach ($items as $item) {
            $rows[] = [
                'tally_company_id' => $companyId,
                'tally_guid' => (string) $item['tally_guid'],
                'master_id' => InputNormalizer::nullableInt($item['master_id'] ?? null),
                'alter_id' => (int) ($item['alter_id'] ?? 0),
                'name' => mb_substr((string) $item['name'], 0, 191),
                'parent_name' => InputNormalizer::nullableString($item['parent_name'] ?? null, 191),
                'parent_guid' => InputNormalizer::nullableString($item['parent_guid'] ?? null, 64),
                'hsn_code' => InputNormalizer::nullableString($item['hsn_code'] ?? null, 20),
                'gst_rate' => InputNormalizer::nullableDecimal($item['gst_rate'] ?? null, 2),
                'deleted_in_tally_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $rows;
    }

    /**
     * Map incoming godown records into multi-DB safe upsert rows.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    protected function mapGodowns(int $companyId, array $items, mixed $now): array
    {
        $rows = [];

        foreach ($items as $item) {
            $rows[] = [
                'tally_company_id' => $companyId,
                'tally_guid' => (string) $item['tally_guid'],
                'master_id' => InputNormalizer::nullableInt($item['master_id'] ?? null),
                'alter_id' => (int) ($item['alter_id'] ?? 0),
                'name' => mb_substr((string) $item['name'], 0, 191),
                'parent_name' => InputNormalizer::nullableString($item['parent_name'] ?? null, 191),
                'inventory_source_id' => null,
                'sync_to_bagisto' => true,
                'deleted_in_tally_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $rows;
    }

    /**
     * Map incoming stock item records into multi-DB safe upsert rows.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    protected function mapStockItems(int $companyId, array $items, mixed $now): array
    {
        $rows = [];

        foreach ($items as $item) {
            $rows[] = [
                'tally_company_id' => $companyId,
                'tally_guid' => (string) $item['tally_guid'],
                'master_id' => InputNormalizer::nullableInt($item['master_id'] ?? null),
                'alter_id' => (int) ($item['alter_id'] ?? 0),
                'name' => mb_substr((string) $item['name'], 0, 255),
                'part_no' => InputNormalizer::nullableString($item['part_no'] ?? null, 128),
                'stock_group_name' => InputNormalizer::nullableString($item['stock_group_name'] ?? null, 191),
                'stock_group_guid' => InputNormalizer::nullableString($item['stock_group_guid'] ?? null, 64),
                'category_name' => InputNormalizer::nullableString($item['category_name'] ?? null, 191),
                'base_unit' => InputNormalizer::nullableString($item['base_unit'] ?? null, 40),
                'additional_unit' => InputNormalizer::nullableString($item['additional_unit'] ?? null, 40),
                'unit_conversion' => InputNormalizer::nullableDecimal($item['unit_conversion'] ?? null, 4),
                'reorder_level' => InputNormalizer::nullableDecimal($item['reorder_level'] ?? null, 4),
                'min_order_qty' => InputNormalizer::nullableDecimal($item['min_order_qty'] ?? null, 4),
                'has_batches' => (bool) ($item['has_batches'] ?? false),
                'hsn_code' => InputNormalizer::nullableString($item['hsn_code'] ?? null, 20),
                'gst_rate' => InputNormalizer::nullableDecimal($item['gst_rate'] ?? null, 2),
                'gst_taxability' => InputNormalizer::nullableString($item['gst_taxability'] ?? null, 40),
                'opening_qty' => InputNormalizer::nullableDecimal($item['opening_qty'] ?? 0, 4) ?? '0.0000',
                'closing_qty' => InputNormalizer::nullableDecimal($item['closing_qty'] ?? 0, 4) ?? '0.0000',
                'closing_rate' => InputNormalizer::nullableDecimal($item['closing_rate'] ?? 0, 4) ?? '0.0000',
                'closing_qty_display' => InputNormalizer::nullableString($item['closing_qty_display'] ?? null, 80),
                'closing_value' => InputNormalizer::amountFromPaiseOrDecimal($item, 'closing_value_paise', 'closing_value'),
                'standard_cost' => InputNormalizer::nullableDecimal($item['standard_cost'] ?? null, 4),
                'standard_price' => InputNormalizer::nullableDecimal($item['standard_price'] ?? null, 4),
                'aliases_json' => isset($item['aliases']) ? json_encode($item['aliases']) : null,
                'godown_balances_json' => isset($item['godown_balances']) ? json_encode($item['godown_balances']) : null,
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $rows;
    }

    /**
     * Map incoming ledger records into multi-DB safe upsert rows.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    protected function mapLedgers(int $companyId, array $items, mixed $now): array
    {
        $rows = [];

        foreach ($items as $item) {
            $rows[] = [
                'tally_company_id' => $companyId,
                'tally_guid' => (string) $item['tally_guid'],
                'master_id' => InputNormalizer::nullableInt($item['master_id'] ?? null),
                'alter_id' => (int) ($item['alter_id'] ?? 0),
                'name' => mb_substr((string) $item['name'], 0, 255),
                'parent_group' => InputNormalizer::nullableString($item['parent_group'] ?? null, 191),
                'primary_group' => InputNormalizer::nullableString($item['primary_group'] ?? null, 40) ?? 'other',
                'gstin' => InputNormalizer::nullableString($item['gstin'] ?? null, 20),
                'gst_reg_type' => InputNormalizer::nullableString($item['gst_reg_type'] ?? null, 40),
                'pan' => InputNormalizer::nullableString($item['pan'] ?? null, 20),
                'mobile' => InputNormalizer::nullableString($item['mobile'] ?? null, 32),
                'phone' => InputNormalizer::nullableString($item['phone'] ?? null, 32),
                'email' => InputNormalizer::nullableString($item['email'] ?? null, 191),
                'state_name' => InputNormalizer::nullableString($item['state_name'] ?? null, 80),
                'pincode' => InputNormalizer::nullableString($item['pincode'] ?? null, 16),
                'address_text' => InputNormalizer::nullableString($item['address_text'] ?? null),
                'is_billwise_on' => (bool) ($item['is_billwise_on'] ?? false),
                'is_favourite' => false,
                'credit_days' => InputNormalizer::nullableInt($item['credit_days'] ?? null),
                'credit_limit' => InputNormalizer::nullableAmountFromPaiseOrDecimal($item, 'credit_limit_paise', 'credit_limit'),
                'opening_balance' => InputNormalizer::amountFromPaiseOrDecimal($item, 'opening_balance_paise', 'opening_balance'),
                'closing_balance' => InputNormalizer::amountFromPaiseOrDecimal($item, 'closing_balance_paise', 'closing_balance'),
                'deleted_in_tally_at' => null,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $rows;
    }
}
