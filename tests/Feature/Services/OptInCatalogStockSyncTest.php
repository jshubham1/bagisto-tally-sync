<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use OpenTally\BagistoTallySync\Contracts\GstRateFormatterContract;
use OpenTally\BagistoTallySync\Events\TallyStockSynced;
use OpenTally\BagistoTallySync\Jobs\ApplyStockSyncJob;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyGodown;
use OpenTally\BagistoTallySync\Models\TallyStockItem;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Services\SkuMappingService;
use OpenTally\BagistoTallySync\Services\StockSyncService;
use Webkul\Attribute\Models\Attribute;
use Webkul\Product\Models\Product;
use Webkul\Product\Models\ProductFlat;
use Webkul\Product\Models\ProductInventory;
use Webkul\Product\Models\ProductInventoryIndex;

beforeEach(function () {
    Cache::flush();
});

// ============================================================================
// Leaf-SKU Auto-Suggest, Configurable Rejection, And Opt-In Defaults
// ============================================================================

it('auto-suggests leaf simple SKUs, rejects configurable parents, enforces uniqueness, and defaults opt-in flags false', function () {
    $paired = $this->pairTestAgent();

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $simpleExact = Product::factory()->create(['type' => 'simple', 'sku' => 'OT-EXACT-100']);
    $simplePart = Product::factory()->create(['type' => 'simple', 'sku' => 'OT-PART-200']);
    $simpleAlias = Product::factory()->create(['type' => 'simple', 'sku' => 'OT-ALIAS-300']);
    $configurable = Product::factory()->create(['type' => 'configurable', 'sku' => 'OT-CONFIG-400']);

    $item1 = TallyStockItem::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'si-map-001',
        'name' => 'OT-EXACT-100',
        'closing_qty' => '15.0000',
    ]);

    $item2 = TallyStockItem::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'si-map-002',
        'name' => 'Brass Hinge 6 Inch',
        'part_no' => 'OT-PART-200',
        'closing_qty' => '25.0000',
    ]);

    TallyStockItem::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'si-map-003',
        'name' => 'Heavy Tower Bolt',
        'aliases_json' => ['OT-ALIAS-300'],
        'closing_qty' => '10.0000',
    ]);

    TallyStockItem::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'si-map-004',
        'name' => 'OT-CONFIG-400',
        'closing_qty' => '5.0000',
    ]);

    $mappingService = app(SkuMappingService::class);

    $suggestions = collect($mappingService->suggestMappings($company))->keyBy('tally_guid');

    expect($suggestions->has('si-map-001'))->toBeTrue()
        ->and($suggestions['si-map-001']['match_method'])->toBe('exact_sku')
        ->and($suggestions['si-map-001']['product_id'])->toBe((int) $simpleExact->id)
        ->and($suggestions['si-map-002']['match_method'])->toBe('part_no')
        ->and($suggestions['si-map-002']['product_id'])->toBe((int) $simplePart->id)
        ->and($suggestions['si-map-003']['match_method'])->toBe('alias')
        ->and($suggestions['si-map-003']['product_id'])->toBe((int) $simpleAlias->id)
        ->and($suggestions->has('si-map-004'))->toBeFalse();

    expect(fn () => $mappingService->mapSku($company, $item1, (int) $configurable->id))
        ->toThrow(InvalidArgumentException::class);

    $mapping = $mappingService->mapSku($company, $item1, (int) $simpleExact->id);

    expect($mapping->sync_stock_enabled)->toBeFalse()
        ->and($mapping->sync_hsn_gst_enabled)->toBeFalse()
        ->and($mapping->sync_price_enabled)->toBeFalse();

    expect(fn () => $mappingService->mapSku($company, $item2, (int) $simpleExact->id))
        ->toThrow(InvalidArgumentException::class);
});

// ============================================================================
// Opt-In Stock Sync, Godown Aggregation, Clamping, Indexer Reload, And EAV Fill
// ============================================================================

it('respects opt-in toggles, aggregates godowns, clamps stock, reloads InventoryIndexer, and fills empty HSN/GST', function () {
    Event::fake([TallyStockSynced::class]);

    $paired = $this->pairTestAgent();

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $sourceId = (int) DB::table('inventory_sources')->where('status', 1)->orderBy('id')->value('id');

    TallyGodown::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'gd-showroom',
        'name' => 'Showroom',
        'inventory_source_id' => $sourceId,
        'sync_to_bagisto' => true,
    ]);

    TallyGodown::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'gd-warehouse',
        'name' => 'Warehouse',
        'inventory_source_id' => $sourceId,
        'sync_to_bagisto' => true,
    ]);

    TallyGodown::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'gd-damaged',
        'name' => 'Damaged',
        'inventory_source_id' => $sourceId,
        'sync_to_bagisto' => false,
    ]);

    $simpleProduct = Product::factory()->create(['type' => 'simple', 'sku' => 'OT-SYNC-001']);
    $negativeProduct = Product::factory()->create(['type' => 'simple', 'sku' => 'OT-SYNC-NEG']);

    $channel = core()->getDefaultChannel();

    ProductFlat::create([
        'sku' => $simpleProduct->sku,
        'type' => 'simple',
        'product_id' => $simpleProduct->id,
        'channel' => $channel->code,
        'locale' => 'en',
        'attribute_family_id' => $simpleProduct->attribute_family_id,
        'quantity' => 0,
    ]);

    $itemPositive = TallyStockItem::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'si-sync-001',
        'name' => 'Mortise Lock',
        'hsn_code' => '83014090',
        'gst_rate' => '18.00',
        'closing_qty' => '20.0000',
        'godown_balances_json' => [
            ['godown_guid' => 'gd-showroom', 'godown_name' => 'Showroom', 'closing_qty' => 7.4],
            ['godown_guid' => 'gd-warehouse', 'godown_name' => 'Warehouse', 'closing_qty' => 5.5],
            ['godown_guid' => 'gd-damaged', 'godown_name' => 'Damaged', 'closing_qty' => 99.0],
        ],
    ]);

    $itemNegative = TallyStockItem::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'si-sync-neg',
        'name' => 'Negative Stock Bolt',
        'closing_qty' => '-4.5000',
    ]);

    $mappingService = app(SkuMappingService::class);
    $stockSyncService = app(StockSyncService::class);

    $mapping1 = $mappingService->mapSku($company, $itemPositive, (int) $simpleProduct->id, [
        'qty_multiplier' => 2.0,
        'sync_stock_enabled' => true,
        'sync_hsn_gst_enabled' => true,
    ]);

    $mappingService->mapSku($company, $itemNegative, (int) $negativeProduct->id, [
        'sync_stock_enabled' => true,
    ]);

    $offResult = $stockSyncService->syncCompany($company);

    expect($offResult['affected_product_ids'])->toBeEmpty()
        ->and(ProductInventory::where('product_id', $simpleProduct->id)->exists())->toBeFalse();

    $company->update([
        'auto_sync_stock' => true,
        'auto_sync_hsn_gst' => true,
    ]);
    $company->refresh();

    $dryRun = $mappingService->previewDryRun($company, $stockSyncService);

    expect($dryRun['dry_run'])->toBeTrue()
        ->and($dryRun['affected_product_ids'])->toContain((int) $simpleProduct->id)
        ->and(ProductInventory::where('product_id', $simpleProduct->id)->exists())->toBeFalse();

    $hsnAttr = Attribute::firstOrCreate(
        ['code' => 'hsn_code'],
        ['admin_name' => 'HSN Code', 'type' => 'text', 'value_per_locale' => 0, 'value_per_channel' => 0]
    );

    $gstAttr = Attribute::firstOrCreate(
        ['code' => 'gst_rate'],
        ['admin_name' => 'GST Rate', 'type' => 'text', 'value_per_locale' => 0, 'value_per_channel' => 0]
    );

    app()->bind(GstRateFormatterContract::class, static fn () => new class implements GstRateFormatterContract
    {
        public function format(?string $rate): ?string
        {
            if ($rate === null) {
                return null;
            }

            return rtrim(rtrim($rate, '0'), '.').'%';
        }
    });

    DB::table('product_attribute_values')->insert([
        'product_id' => $simpleProduct->id,
        'attribute_id' => $hsnAttr->id,
        'unique_id' => "{$simpleProduct->id}|{$hsnAttr->id}",
        'text_value' => 'EXISTING-HSN',
    ]);

    $job = new ApplyStockSyncJob((int) $company->id, ['si-sync-001', 'si-sync-neg']);

    $job->handle(app(StockSyncService::class), app(TallyCompanyRepository::class));

    $invPositive = ProductInventory::where('product_id', $simpleProduct->id)
        ->where('inventory_source_id', $sourceId)
        ->where('vendor_id', 0)
        ->first();

    $invNegative = ProductInventory::where('product_id', $negativeProduct->id)
        ->where('inventory_source_id', $sourceId)
        ->where('vendor_id', 0)
        ->first();

    $indexPositive = ProductInventoryIndex::where('product_id', $simpleProduct->id)
        ->where('channel_id', $channel->id)
        ->first();

    $flatPositive = ProductFlat::where('product_id', $simpleProduct->id)
        ->where('channel', $channel->code)
        ->first();

    $hsnStored = DB::table('product_attribute_values')
        ->where('unique_id', "{$simpleProduct->id}|{$hsnAttr->id}")
        ->value('text_value');

    $gstStored = DB::table('product_attribute_values')
        ->where('unique_id', "{$simpleProduct->id}|{$gstAttr->id}")
        ->value('text_value');

    expect($invPositive)->not->toBeNull()
        ->and((int) $invPositive->qty)->toBe(25)
        ->and($invNegative)->not->toBeNull()
        ->and((int) $invNegative->qty)->toBe(0)
        ->and($indexPositive)->not->toBeNull()
        ->and((int) $indexPositive->qty)->toBe(25)
        ->and((int) $flatPositive->quantity)->toBe(25)
        ->and($hsnStored)->toBe('EXISTING-HSN')
        ->and($gstStored)->toBe('18%')
        ->and($mapping1->fresh()->last_pushed_qty)->toBe(25);

    Event::assertDispatched(TallyStockSynced::class, function (TallyStockSynced $event) use ($simpleProduct, $negativeProduct): bool {
        return in_array((int) $simpleProduct->id, $event->affectedProductIds, true)
            && in_array((int) $negativeProduct->id, $event->affectedProductIds, true);
    });
});
