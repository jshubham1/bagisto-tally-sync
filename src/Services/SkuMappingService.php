<?php

namespace OpenTally\BagistoTallySync\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallySkuMapping;
use OpenTally\BagistoTallySync\Models\TallyStockItem;
use OpenTally\BagistoTallySync\Repositories\TallySkuMappingRepository;
use OpenTally\BagistoTallySync\Repositories\TallyStockItemRepository;
use OpenTally\BagistoTallySync\Support\InputNormalizer;
use Webkul\Product\Models\ProductProxy;

class SkuMappingService
{
    /**
     * Create a new service instance.
     */
    public function __construct(
        protected TallySkuMappingRepository $skuMappingRepository,
        protected TallyStockItemRepository $stockItemRepository,
    ) {}

    /**
     * Suggest automatic leaf-simple Bagisto SKU matches by exact SKU, part number, or alias.
     *
     * @return array<int, array<string, mixed>>
     */
    public function suggestMappings(TallyCompany $company, int $limit = 100): array
    {
        $mappedItemIds = DB::table('tally_sku_mappings')
            ->where('tally_company_id', $company->id)
            ->pluck('tally_stock_item_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $mappedProductIds = DB::table('tally_sku_mappings')
            ->where('tally_company_id', $company->id)
            ->whereNotNull('product_id')
            ->pluck('product_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $itemsQuery = $this->stockItemRepository
            ->getModel()
            ->newQuery()
            ->where('tally_company_id', $company->id)
            ->whereNull('deleted_in_tally_at')
            ->orderBy('id');

        if ($mappedItemIds !== []) {
            $itemsQuery->whereNotIn('id', $mappedItemIds);
        }

        $unmappedItems = $itemsQuery->get();

        if ($unmappedItems->isEmpty()) {
            return [];
        }

        $simpleProductsQuery = DB::table('products')
            ->select(['id', 'sku', 'type'])
            ->where('type', 'simple');

        if ($mappedProductIds !== []) {
            $simpleProductsQuery->whereNotIn('id', $mappedProductIds);
        }

        $productsByLowerSku = [];

        foreach ($simpleProductsQuery->get() as $product) {
            $lowerSku = strtolower(trim((string) $product->sku));

            if ($lowerSku !== '') {
                $productsByLowerSku[$lowerSku] = [
                    'id' => (int) $product->id,
                    'sku' => (string) $product->sku,
                ];
            }
        }

        $suggestions = [];

        $claimedProductIds = [];

        foreach ($unmappedItems as $item) {
            if (count($suggestions) >= $limit) {
                break;
            }

            $match = $this->matchItemToSimpleProduct($item, $productsByLowerSku, $claimedProductIds);

            if ($match === null) {
                continue;
            }

            $claimedProductIds[$match['product_id']] = true;

            $suggestions[] = [
                'tally_stock_item_id' => (int) $item->id,
                'tally_guid' => $item->tally_guid,
                'tally_name' => $item->name,
                'part_no' => $item->part_no,
                'closing_qty' => (string) $item->closing_qty,
                'product_id' => $match['product_id'],
                'bagisto_sku' => $match['bagisto_sku'],
                'match_method' => $match['match_method'],
            ];
        }

        return $suggestions;
    }

    /**
     * Map a Tally stock item to a Bagisto leaf simple SKU with opt-in sync flags defaulting to false.
     *
     * @param  array<string, mixed>  $options
     */
    public function mapSku(
        TallyCompany $company,
        TallyStockItem $stockItem,
        int $productId,
        array $options = [],
        ?int $adminId = null,
    ): TallySkuMapping {
        if ((int) $stockItem->tally_company_id !== (int) $company->id) {
            throw new InvalidArgumentException('Stock item does not belong to the specified Tally company.');
        }

        $productClass = ProductProxy::modelClass();

        $product = $productClass::query()->find($productId);

        if ($product === null) {
            throw new InvalidArgumentException("Bagisto product #{$productId} not found.");
        }

        if ($product->type !== 'simple') {
            throw new InvalidArgumentException(
                "Only leaf 'simple' Bagisto SKUs can be mapped; product #{$productId} has type '{$product->type}'."
            );
        }

        $duplicateProductMapping = $this->skuMappingRepository
            ->getModel()
            ->newQuery()
            ->where('tally_company_id', $company->id)
            ->where('product_id', $productId)
            ->where('tally_stock_item_id', '!=', $stockItem->id)
            ->first();

        if ($duplicateProductMapping instanceof TallySkuMapping) {
            throw new InvalidArgumentException(
                "Bagisto product #{$productId} is already mapped to another Tally stock item in this company."
            );
        }

        $multiplier = (float) ($options['qty_multiplier'] ?? 1.0);

        if ($multiplier <= 0) {
            throw new InvalidArgumentException('Quantity multiplier must be greater than zero.');
        }

        $matchMethod = InputNormalizer::nullableString($options['match_method'] ?? null, 24) ?? 'manual';

        if (! in_array($matchMethod, ['exact_sku', 'part_no', 'alias', 'manual'], true)) {
            $matchMethod = 'manual';
        }

        $now = now();

        DB::table('tally_sku_mappings')->upsert(
            [[
                'tally_company_id' => (int) $company->id,
                'tally_stock_item_id' => (int) $stockItem->id,
                'product_id' => (int) $product->id,
                'bagisto_sku' => mb_substr((string) $product->sku, 0, 191),
                'match_method' => $matchMethod,
                'qty_multiplier' => number_format($multiplier, 4, '.', ''),
                'sync_stock_enabled' => (bool) ($options['sync_stock_enabled'] ?? false),
                'sync_hsn_gst_enabled' => (bool) ($options['sync_hsn_gst_enabled'] ?? false),
                'sync_price_enabled' => (bool) ($options['sync_price_enabled'] ?? false),
                'mapped_by_admin_id' => $adminId,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['tally_stock_item_id'],
            [
                'product_id',
                'bagisto_sku',
                'match_method',
                'qty_multiplier',
                'sync_stock_enabled',
                'sync_hsn_gst_enabled',
                'sync_price_enabled',
                'mapped_by_admin_id',
                'updated_at',
            ]
        );

        return $this->skuMappingRepository
            ->getModel()
            ->newQuery()
            ->where('tally_stock_item_id', $stockItem->id)
            ->firstOrFail();
    }

    /**
     * Remove an existing SKU mapping record.
     */
    public function unmapSku(TallySkuMapping $mapping): bool
    {
        return (bool) $this->skuMappingRepository->delete($mapping->id);
    }

    /**
     * Run a non-mutating dry-run stock, HSN/GST, and price sync preview for a company.
     *
     * @param  array<int, string>  $stockItemGuids
     * @return array<string, mixed>
     */
    public function previewDryRun(TallyCompany $company, StockSyncService $stockSyncService, array $stockItemGuids = []): array
    {
        return $stockSyncService->syncCompany($company, $stockItemGuids, true);
    }

    /**
     * Match a single Tally stock item against simple Bagisto SKUs in exact_sku, part_no, alias order.
     *
     * @param  array<string, array{id: int, sku: string}>  $productsByLowerSku
     * @param  array<int, bool>  $claimedProductIds
     * @return array{product_id: int, bagisto_sku: string, match_method: string}|null
     */
    protected function matchItemToSimpleProduct(
        TallyStockItem $item,
        array $productsByLowerSku,
        array $claimedProductIds,
    ): ?array {
        $candidates = [];

        $lowerName = strtolower(trim((string) $item->name));

        if ($lowerName !== '') {
            $candidates[] = ['key' => $lowerName, 'method' => 'exact_sku'];
        }

        $lowerPartNo = $item->part_no !== null ? strtolower(trim((string) $item->part_no)) : '';

        if ($lowerPartNo !== '') {
            $candidates[] = ['key' => $lowerPartNo, 'method' => 'part_no'];
        }

        $aliases = is_array($item->aliases_json) ? $item->aliases_json : [];

        foreach ($aliases as $alias) {
            $lowerAlias = strtolower(trim((string) $alias));

            if ($lowerAlias !== '') {
                $candidates[] = ['key' => $lowerAlias, 'method' => 'alias'];
            }
        }

        foreach ($candidates as $candidate) {
            $matched = $productsByLowerSku[$candidate['key']] ?? null;

            if (
                $matched === null
                || isset($claimedProductIds[$matched['id']])
            ) {
                continue;
            }

            return [
                'product_id' => $matched['id'],
                'bagisto_sku' => $matched['sku'],
                'match_method' => $candidate['method'],
            ];
        }

        return null;
    }
}
