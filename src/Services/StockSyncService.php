<?php

namespace OpenTally\BagistoTallySync\Services;

use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Contracts\GstRateFormatterContract;
use OpenTally\BagistoTallySync\Contracts\TallyCatalogBridgeContract;
use OpenTally\BagistoTallySync\Events\TallyStockSynced;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyGodown;
use OpenTally\BagistoTallySync\Models\TallySkuMapping;
use OpenTally\BagistoTallySync\Models\TallyStockItem;
use OpenTally\BagistoTallySync\Repositories\TallyGodownRepository;
use OpenTally\BagistoTallySync\Repositories\TallySkuMappingRepository;
use Webkul\Product\Helpers\Indexers\Flat as FlatIndexer;
use Webkul\Product\Helpers\Indexers\Inventory as InventoryIndexer;
use Webkul\Product\Models\ProductProxy;

class StockSyncService
{
    /**
     * Create a new service instance.
     */
    public function __construct(
        protected TallySkuMappingRepository $skuMappingRepository,
        protected TallyGodownRepository $godownRepository,
        protected GstRateFormatterContract $gstRateFormatter,
        protected TallyCatalogBridgeContract $catalogBridge,
        protected InventoryIndexer $inventoryIndexer,
        protected FlatIndexer $flatIndexer,
    ) {}

    /**
     * Apply or preview opt-in Tally stock, HSN/GST, and price updates to mapped leaf simple SKUs.
     *
     * @param  array<int, string>  $updatedItemGuids
     * @return array<string, mixed>
     */
    public function syncCompany(
        TallyCompany $company,
        array $updatedItemGuids = [],
        bool $dryRun = false,
    ): array {
        $mappingsQuery = $this->skuMappingRepository
            ->getModel()
            ->newQuery()
            ->with(['stockItem', 'product'])
            ->where('tally_company_id', $company->id)
            ->whereNotNull('product_id');

        if ($updatedItemGuids !== []) {
            $mappingsQuery->whereHas('stockItem', static function ($query) use ($updatedItemGuids): void {
                $query->whereIn('tally_guid', $updatedItemGuids)
                    ->whereNull('deleted_in_tally_at');
            });
        } else {
            $mappingsQuery->whereHas('stockItem', static function ($query): void {
                $query->whereNull('deleted_in_tally_at');
            });
        }

        $mappings = $mappingsQuery->get();

        $defaultSourceId = $this->resolveDefaultInventorySourceId();

        $previewItems = [];

        $stockChangedProductIds = [];

        $eavChangedProductIds = [];

        $changedAttributes = [];

        $inventoryUpserts = [];

        $mappingPushUpdates = [];

        if (
            $company->auto_sync_stock
            && $defaultSourceId !== null
        ) {
            $eligibleStockProductIds = [];

            foreach ($mappings as $mapping) {
                if (
                    $mapping->sync_stock_enabled
                    && $mapping->product !== null
                    && $mapping->product->type === 'simple'
                    && $mapping->stockItem instanceof TallyStockItem
                ) {
                    $eligibleStockProductIds[] = (int) $mapping->product_id;
                }
            }

            $eligibleStockProductIds = array_values(array_unique($eligibleStockProductIds));

            if ($eligibleStockProductIds !== []) {
                $aggregated = $this->aggregateStockAcrossMappedCompanies($eligibleStockProductIds, $defaultSourceId);

                $existingInventories = $this->loadCurrentInventories($eligibleStockProductIds);

                foreach ($aggregated as $productId => $sourceTotals) {
                    foreach ($sourceTotals as $sourceId => $rawTotal) {
                        $clampedQty = (int) max(0, floor($rawTotal));

                        $currentQty = $existingInventories[$productId][$sourceId] ?? null;

                        $willChange = $currentQty === null || $currentQty !== $clampedQty;

                        $previewItems[] = [
                            'product_id' => $productId,
                            'inventory_source_id' => $sourceId,
                            'current_qty' => $currentQty,
                            'proposed_qty' => $clampedQty,
                            'will_change' => $willChange,
                            'dimension' => 'stock',
                        ];

                        if ($willChange) {
                            $inventoryUpserts[] = [
                                'product_id' => $productId,
                                'inventory_source_id' => $sourceId,
                                'vendor_id' => 0,
                                'qty' => $clampedQty,
                            ];

                            $stockChangedProductIds[$productId] = true;
                        }
                    }
                }

                foreach ($mappings as $mapping) {
                    $pid = (int) $mapping->product_id;

                    if (
                        $mapping->sync_stock_enabled
                        && isset($aggregated[$pid])
                    ) {
                        $sumForProduct = 0;

                        foreach ($aggregated[$pid] as $rawTotal) {
                            $sumForProduct += (int) max(0, floor($rawTotal));
                        }

                        $mappingPushUpdates[(int) $mapping->id] = $sumForProduct;
                    }
                }
            }
        }

        $attributePlan = $this->buildOptInEavPlan($company, $mappings);

        foreach ($attributePlan['preview'] as $itemPreview) {
            $previewItems[] = $itemPreview;
        }

        foreach ($attributePlan['changed_product_ids'] as $pid) {
            $eavChangedProductIds[$pid] = true;
        }

        foreach ($attributePlan['changed_attributes'] as $attrCode) {
            $changedAttributes[$attrCode] = true;
        }

        if ($stockChangedProductIds !== []) {
            $changedAttributes['qty'] = true;
        }

        $allAffectedProductIds = array_values(array_unique(array_merge(
            array_keys($stockChangedProductIds),
            array_keys($eavChangedProductIds)
        )));

        if ($dryRun) {
            return [
                'dry_run' => true,
                'company_id' => (int) $company->id,
                'global_toggles' => [
                    'auto_sync_stock' => (bool) $company->auto_sync_stock,
                    'auto_sync_hsn_gst' => (bool) $company->auto_sync_hsn_gst,
                    'auto_sync_price' => (bool) $company->auto_sync_price,
                ],
                'affected_product_ids' => $allAffectedProductIds,
                'changed_attributes' => array_keys($changedAttributes),
                'changes' => $previewItems,
            ];
        }

        $now = now();

        if (
            $inventoryUpserts !== []
            || $attributePlan['upserts'] !== []
        ) {
            DB::transaction(function () use ($inventoryUpserts, $mappingPushUpdates, $attributePlan, $now): void {
                if ($inventoryUpserts !== []) {
                    DB::table('product_inventories')->upsert(
                        $inventoryUpserts,
                        ['product_id', 'inventory_source_id', 'vendor_id'],
                        ['qty']
                    );
                }

                foreach ($mappingPushUpdates as $mappingId => $pushedQty) {
                    DB::table('tally_sku_mappings')
                        ->where('id', $mappingId)
                        ->update([
                            'last_pushed_qty' => $pushedQty,
                            'last_pushed_at' => $now,
                            'updated_at' => $now,
                        ]);
                }

                foreach ($attributePlan['upserts'] as $column => $rows) {
                    DB::table('product_attribute_values')->upsert(
                        $rows,
                        ['unique_id'],
                        [$column]
                    );
                }
            });
        }

        if ($allAffectedProductIds !== []) {
            $productClass = ProductProxy::modelClass();

            $products = $productClass::query()
                ->whereIn('id', $allAffectedProductIds)
                ->get();

            $products->load([
                'inventories',
                'ordered_inventories',
                'inventory_indices',
            ]);

            $this->inventoryIndexer->reindexBatch($products->all());

            $this->flatIndexer->refreshDerivedColumns($allAffectedProductIds);
        }

        $changedAttrList = array_keys($changedAttributes);

        $this->catalogBridge->onStockSynced((int) $company->id, $allAffectedProductIds, $changedAttrList);

        TallyStockSynced::dispatch((int) $company->id, $allAffectedProductIds, $updatedItemGuids);

        return [
            'dry_run' => false,
            'company_id' => (int) $company->id,
            'affected_product_ids' => $allAffectedProductIds,
            'changed_attributes' => $changedAttrList,
            'changes' => $previewItems,
        ];
    }

    /**
     * Sum stock quantities across all opted-in mapped companies and godowns per (product_id, inventory_source_id).
     *
     * @param  array<int, int>  $productIds
     * @return array<int, array<int, float>>
     */
    protected function aggregateStockAcrossMappedCompanies(array $productIds, int $defaultSourceId): array
    {
        $allMappings = $this->skuMappingRepository
            ->getModel()
            ->newQuery()
            ->with(['company', 'stockItem'])
            ->whereIn('product_id', $productIds)
            ->where('sync_stock_enabled', true)
            ->get();

        $companyIds = $allMappings
            ->pluck('tally_company_id')
            ->unique()
            ->values()
            ->all();

        $godownsByCompany = $this->loadGodownsByCompany($companyIds);

        $totals = [];

        foreach ($allMappings as $mapping) {
            $company = $mapping->company;

            $item = $mapping->stockItem;

            if (
                ! $company instanceof TallyCompany
                || ! $company->auto_sync_stock
                || ! $item instanceof TallyStockItem
                || $item->deleted_in_tally_at !== null
            ) {
                continue;
            }

            $productId = (int) $mapping->product_id;

            $multiplier = (float) $mapping->qty_multiplier;

            $companyGodowns = $godownsByCompany[(int) $company->id] ?? [];

            $sourceQuantities = $this->resolveItemSourceQuantities($item, $companyGodowns, $defaultSourceId);

            foreach ($sourceQuantities as $sourceId => $qty) {
                if (! isset($totals[$productId][$sourceId])) {
                    $totals[$productId][$sourceId] = 0.0;
                }

                $totals[$productId][$sourceId] += ($qty * $multiplier);
            }
        }

        return $totals;
    }

    /**
     * Resolve per-inventory-source quantities for a single stock item respecting godown mappings.
     *
     * @param  array{by_guid: array<string, TallyGodown>, by_name: array<string, TallyGodown>, first_source_id: int|null}  $companyGodowns
     * @return array<int, float>
     */
    protected function resolveItemSourceQuantities(
        TallyStockItem $item,
        array $companyGodowns,
        int $defaultSourceId,
    ): array {
        $godownBalances = is_array($item->godown_balances_json) ? $item->godown_balances_json : [];

        if ($godownBalances === []) {
            $fallbackSource = $companyGodowns['first_source_id'] ?? $defaultSourceId;

            return [$fallbackSource => (float) $item->closing_qty];
        }

        $result = [];

        foreach ($godownBalances as $key => $entry) {
            if (is_array($entry)) {
                $guid = isset($entry['godown_guid']) ? trim((string) $entry['godown_guid']) : '';

                $name = strtolower(trim((string) ($entry['godown_name'] ?? $entry['name'] ?? (is_string($key) ? $key : ''))));

                $qty = (float) ($entry['closing_qty'] ?? $entry['qty'] ?? 0);
            } else {
                $guid = '';

                $name = strtolower(trim((string) $key));

                $qty = (float) $entry;
            }

            $godown = null;

            if (
                $guid !== ''
                && isset($companyGodowns['by_guid'][$guid])
            ) {
                $godown = $companyGodowns['by_guid'][$guid];
            } elseif (
                $name !== ''
                && isset($companyGodowns['by_name'][$name])
            ) {
                $godown = $companyGodowns['by_name'][$name];
            }

            if ($godown instanceof TallyGodown) {
                if (
                    ! $godown->sync_to_bagisto
                    || $godown->deleted_in_tally_at !== null
                ) {
                    continue;
                }

                $targetSourceId = $godown->inventory_source_id !== null
                    ? (int) $godown->inventory_source_id
                    : ($companyGodowns['first_source_id'] ?? $defaultSourceId);
            } else {
                $targetSourceId = $companyGodowns['first_source_id'] ?? $defaultSourceId;
            }

            if (! isset($result[$targetSourceId])) {
                $result[$targetSourceId] = 0.0;
            }

            $result[$targetSourceId] += $qty;
        }

        return $result;
    }

    /**
     * Load godown mappings keyed by GUID and lowercase name for a set of companies.
     *
     * @param  array<int, int>  $companyIds
     * @return array<int, array{by_guid: array<string, TallyGodown>, by_name: array<string, TallyGodown>, first_source_id: int|null}>
     */
    protected function loadGodownsByCompany(array $companyIds): array
    {
        if ($companyIds === []) {
            return [];
        }

        $godowns = $this->godownRepository
            ->getModel()
            ->newQuery()
            ->whereIn('tally_company_id', $companyIds)
            ->whereNull('deleted_in_tally_at')
            ->orderBy('id')
            ->get();

        $grouped = [];

        foreach ($godowns as $godown) {
            $cid = (int) $godown->tally_company_id;

            if (! isset($grouped[$cid])) {
                $grouped[$cid] = [
                    'by_guid' => [],
                    'by_name' => [],
                    'first_source_id' => null,
                ];
            }

            $grouped[$cid]['by_guid'][$godown->tally_guid] = $godown;
            $grouped[$cid]['by_name'][strtolower(trim((string) $godown->name))] = $godown;

            if (
                $grouped[$cid]['first_source_id'] === null
                && $godown->sync_to_bagisto
                && $godown->inventory_source_id !== null
            ) {
                $grouped[$cid]['first_source_id'] = (int) $godown->inventory_source_id;
            }
        }

        return $grouped;
    }

    /**
     * Build the opt-in EAV fill-if-empty HSN/GST and optional price update plan.
     *
     * @param  iterable<int, TallySkuMapping>  $mappings
     * @return array{upserts: array<string, array<int, array<string, mixed>>>, preview: array<int, array<string, mixed>>, changed_product_ids: array<int, int>, changed_attributes: array<int, string>}
     */
    protected function buildOptInEavPlan(TallyCompany $company, iterable $mappings): array
    {
        $wantHsnGst = (bool) $company->auto_sync_hsn_gst;

        $wantPrice = (bool) $company->auto_sync_price;

        if (
            ! $wantHsnGst
            && ! $wantPrice
        ) {
            return [
                'upserts' => [],
                'preview' => [],
                'changed_product_ids' => [],
                'changed_attributes' => [],
            ];
        }

        $codes = [];

        if ($wantHsnGst) {
            $codes[] = 'hsn_code';
            $codes[] = 'gst_rate';
        }

        if ($wantPrice) {
            $codes[] = 'price';
        }

        $attributes = DB::table('attributes')
            ->whereIn('code', $codes)
            ->get()
            ->keyBy('code');

        if ($attributes->isEmpty()) {
            return [
                'upserts' => [],
                'preview' => [],
                'changed_product_ids' => [],
                'changed_attributes' => [],
            ];
        }

        $defaultChannel = core()->getDefaultChannel()?->code;

        $defaultLocale = core()->getDefaultLocaleCodeFromDefaultChannel() ?: 'en';

        $upserts = [];

        $preview = [];

        $changedProductIds = [];

        $changedAttributes = [];

        foreach ($mappings as $mapping) {
            if (
                $mapping->product === null
                || $mapping->product->type !== 'simple'
                || ! $mapping->stockItem instanceof TallyStockItem
            ) {
                continue;
            }

            $productId = (int) $mapping->product_id;

            $item = $mapping->stockItem;

            if (
                $wantHsnGst
                && $mapping->sync_hsn_gst_enabled
            ) {
                $hsnAttr = $attributes->get('hsn_code');

                if (
                    $hsnAttr !== null
                    && is_string($item->hsn_code)
                    && trim($item->hsn_code) !== ''
                ) {
                    $this->planEavAttributeWrite(
                        $hsnAttr,
                        $productId,
                        trim($item->hsn_code),
                        true,
                        $defaultChannel,
                        $defaultLocale,
                        $upserts,
                        $preview,
                        $changedProductIds,
                        $changedAttributes
                    );
                }

                $gstAttr = $attributes->get('gst_rate');

                $formattedGst = $this->gstRateFormatter->format(
                    $item->gst_rate !== null ? (string) $item->gst_rate : null
                );

                if (
                    $gstAttr !== null
                    && $formattedGst !== null
                    && $formattedGst !== ''
                ) {
                    $this->planEavAttributeWrite(
                        $gstAttr,
                        $productId,
                        $formattedGst,
                        true,
                        $defaultChannel,
                        $defaultLocale,
                        $upserts,
                        $preview,
                        $changedProductIds,
                        $changedAttributes
                    );
                }
            }

            if (
                $wantPrice
                && $mapping->sync_price_enabled
                && $item->standard_price !== null
                && (float) $item->standard_price > 0
            ) {
                $priceAttr = $attributes->get('price');

                if ($priceAttr !== null) {
                    $this->planEavAttributeWrite(
                        $priceAttr,
                        $productId,
                        (float) $item->standard_price,
                        false,
                        $defaultChannel,
                        $defaultLocale,
                        $upserts,
                        $preview,
                        $changedProductIds,
                        $changedAttributes
                    );
                }
            }
        }

        return [
            'upserts' => $upserts,
            'preview' => $preview,
            'changed_product_ids' => array_values(array_unique($changedProductIds)),
            'changed_attributes' => array_values(array_unique($changedAttributes)),
        ];
    }

    /**
     * Evaluate and append a single EAV attribute write respecting unique_id and fill-if-empty rules.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $upserts
     * @param  array<int, array<string, mixed>>  $preview
     * @param  array<int, int>  $changedProductIds
     * @param  array<int, string>  $changedAttributes
     */
    protected function planEavAttributeWrite(
        object $attribute,
        int $productId,
        mixed $proposedValue,
        bool $fillIfEmptyOnly,
        ?string $defaultChannel,
        string $defaultLocale,
        array &$upserts,
        array &$preview,
        array &$changedProductIds,
        array &$changedAttributes,
    ): void {
        $column = $this->resolveAttributeValueColumn((string) $attribute->type);

        $channel = (bool) $attribute->value_per_channel ? $defaultChannel : null;

        $locale = (bool) $attribute->value_per_locale ? $defaultLocale : null;

        $uniqueId = implode('|', array_filter([
            $channel,
            $locale,
            (string) $productId,
            (string) $attribute->id,
        ], static fn (?string $segment): bool => $segment !== null && $segment !== ''));

        $existing = DB::table('product_attribute_values')
            ->where('unique_id', $uniqueId)
            ->first();

        $currentValue = $existing !== null ? $existing->{$column} : null;

        $isCurrentEmpty = $currentValue === null
            || (
                is_string($currentValue)
                && trim($currentValue) === ''
            );

        if (
            $fillIfEmptyOnly
            && ! $isCurrentEmpty
        ) {
            return;
        }

        if (
            ! $isCurrentEmpty
            && (string) $currentValue === (string) $proposedValue
        ) {
            return;
        }

        $upserts[$column][] = [
            'product_id' => $productId,
            'attribute_id' => (int) $attribute->id,
            'channel' => $channel,
            'locale' => $locale,
            'unique_id' => $uniqueId,
            $column => $proposedValue,
        ];

        $preview[] = [
            'product_id' => $productId,
            'dimension' => (string) $attribute->code,
            'unique_id' => $uniqueId,
            'current_value' => $currentValue,
            'proposed_value' => $proposedValue,
            'will_change' => true,
        ];

        $changedProductIds[] = $productId;
        $changedAttributes[] = (string) $attribute->code;
    }

    /**
     * Map a Bagisto attribute type to its storage column in product_attribute_values.
     */
    protected function resolveAttributeValueColumn(string $attributeType): string
    {
        return match ($attributeType) {
            'price' => 'float_value',
            'boolean' => 'boolean_value',
            'select' => 'integer_value',
            'datetime' => 'datetime_value',
            'date' => 'date_value',
            default => 'text_value',
        };
    }

    /**
     * Load existing vendor_id = 0 product inventories indexed by product_id and inventory_source_id.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, array<int, int>>
     */
    protected function loadCurrentInventories(array $productIds): array
    {
        $rows = DB::table('product_inventories')
            ->select(['product_id', 'inventory_source_id', 'qty'])
            ->whereIn('product_id', $productIds)
            ->where('vendor_id', 0)
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->product_id][(int) $row->inventory_source_id] = (int) $row->qty;
        }

        return $map;
    }

    /**
     * Resolve the default active Bagisto inventory source ID.
     */
    protected function resolveDefaultInventorySourceId(): ?int
    {
        $id = DB::table('inventory_sources')
            ->where('status', true)
            ->orderBy('priority')
            ->orderBy('id')
            ->value('id');

        if ($id !== null) {
            return (int) $id;
        }

        $fallback = DB::table('inventory_sources')
            ->orderBy('id')
            ->value('id');

        return $fallback !== null ? (int) $fallback : null;
    }
}
