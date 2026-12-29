<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use OpenTally\BagistoTallySync\Http\Requests\PriceOverrideRequest;
use OpenTally\BagistoTallySync\Http\Requests\StoreSkuMappingRequest;
use OpenTally\BagistoTallySync\Http\Requests\SyncCatalogStockRequest;
use OpenTally\BagistoTallySync\Models\TallySkuMapping;
use OpenTally\BagistoTallySync\Models\TallyStockItem;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyGodownRepository;
use OpenTally\BagistoTallySync\Repositories\TallySkuMappingRepository;
use OpenTally\BagistoTallySync\Repositories\TallyStockItemRepository;
use OpenTally\BagistoTallySync\Services\SkuMappingService;
use OpenTally\BagistoTallySync\Services\StockSyncService;
use Webkul\Inventory\Repositories\InventorySourceRepository;
use Webkul\Product\Repositories\ProductRepository;

class SkuMappingController extends TallyAdminController
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected TallyStockItemRepository $stockItemRepository,
        protected TallySkuMappingRepository $skuMappingRepository,
        protected TallyGodownRepository $godownRepository,
        protected ProductRepository $productRepository,
        protected InventorySourceRepository $inventorySourceRepository,
        protected SkuMappingService $skuMappingService,
        protected StockSyncService $stockSyncService,
    ) {}

    /**
     * Display the 2-Click Opt-In Leaf-SKU Mapper, auto-suggestions, and godown sync controls.
     */
    public function index(Request $request): View
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'stock');

        $suggestions = $company ? $this->skuMappingService->suggestMappings($company, 50) : [];

        $mappings = $company
            ? $this->skuMappingRepository->getModel()->newQuery()
                ->with(['stockItem', 'product'])
                ->where('tally_company_id', $company->id)
                ->orderByDesc('id')
                ->limit(200)
                ->get()
            : collect();

        $stockItems = $company
            ? $this->stockItemRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->limit(300)
                ->get(['id', 'name', 'part_no', 'closing_qty', 'hsn_code', 'gst_rate'])
            : collect();

        $simpleProducts = $this->productRepository->getModel()
            ->newQuery()
            ->where('type', 'simple')
            ->orderBy('sku')
            ->limit(300)
            ->get(['id', 'sku', 'type']);

        $godowns = $company
            ? $this->godownRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->get()
            : collect();

        $inventorySources = $this->inventorySourceRepository->getModel()
            ->newQuery()
            ->orderBy('id')
            ->get(['id', 'code', 'name']);

        return view('tally_sync::admin.stock.mapping', array_merge($chrome, [
            'suggestions' => $suggestions,
            'mappings' => $mappings,
            'stockItems' => $stockItems,
            'simpleProducts' => $simpleProducts,
            'godowns' => $godowns,
            'inventorySources' => $inventorySources,
            'dryRunPreview' => $request->hasSession() ? $request->session()->get('tally_stock_dry_run') : null,
        ]));
    }

    /**
     * Create or update an opt-in leaf simple SKU mapping with opt-in flags defaulting to false.
     */
    public function store(StoreSkuMappingRequest $request): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        if (! $company) {
            abort(422, 'No active Tally company selected.');
        }

        $validated = $request->validated();

        $stockItem = $this->stockItemRepository->getModel()
            ->newQuery()
            ->where('tally_company_id', $company->id)
            ->where('id', (int) $validated['tally_stock_item_id'])
            ->first();

        if (! $stockItem instanceof TallyStockItem) {
            abort(404, 'Tally stock item not found.');
        }

        try {
            $mapping = $this->skuMappingService->mapSku(
                $company,
                $stockItem,
                (int) $validated['product_id'],
                [
                    'match_method' => $validated['match_method'] ?? 'manual',
                    'qty_multiplier' => $validated['qty_multiplier'] ?? 1.0,
                    'sync_stock_enabled' => (bool) ($validated['sync_stock_enabled'] ?? false),
                    'sync_hsn_gst_enabled' => (bool) ($validated['sync_hsn_gst_enabled'] ?? false),
                    'sync_price_enabled' => false,
                ],
                (int) auth()->guard('admin')->id()
            );
        } catch (InvalidArgumentException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => 'invalid_sku_mapping',
                    'message' => $exception->getMessage(),
                ], 422);
            }

            return back()->with('error', $exception->getMessage());
        }

        $message = tally_t('tally_sync::app.stock.mapped-success', ['sku' => (string) $mapping->bagisto_sku]);

        if ($request->expectsJson()) {
            return response()->json([
                'mapping' => $mapping,
                'message' => $message,
            ], 201);
        }

        return back()->with('success', $message);
    }

    /**
     * Remove an existing SKU mapping record scoped to the active company.
     */
    public function destroy(Request $request, int $mappingId): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $mapping = $this->skuMappingRepository->getModel()
            ->newQuery()
            ->where('tally_company_id', $company?->id ?? 0)
            ->where('id', $mappingId)
            ->first();

        if (! $mapping instanceof TallySkuMapping) {
            abort(404, 'SKU mapping not found.');
        }

        $this->skuMappingService->unmapSku($mapping);

        $message = tally_t('tally_sync::app.stock.unmapped-success');

        if ($request->expectsJson()) {
            return response()->json(['deleted' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    /**
     * Preview (dry-run) or execute opt-in stock and HSN/GST synchronization to Bagisto catalog.
     */
    public function sync(SyncCatalogStockRequest $request): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        if (! $company) {
            abort(422, 'No active Tally company selected.');
        }

        $validated = $request->validated();

        $companyUpdates = [];

        if (array_key_exists('auto_sync_stock', $validated)) {
            $companyUpdates['auto_sync_stock'] = (bool) $validated['auto_sync_stock'];
        }

        if (array_key_exists('auto_sync_hsn_gst', $validated)) {
            $companyUpdates['auto_sync_hsn_gst'] = (bool) $validated['auto_sync_hsn_gst'];
        }

        if ($companyUpdates !== []) {
            $company = $this->companyRepository->update($companyUpdates, (int) $company->id);
        }

        foreach ((array) ($validated['godowns'] ?? []) as $godownRow) {
            $godown = $this->godownRepository->getModel()
                ->newQuery()
                ->where('tally_company_id', $company->id)
                ->where('id', (int) $godownRow['id'])
                ->first();

            if ($godown) {
                $this->godownRepository->update([
                    'inventory_source_id' => $godownRow['inventory_source_id'] ?? null,
                    'sync_to_bagisto' => (bool) ($godownRow['sync_to_bagisto'] ?? false),
                ], (int) $godown->id);
            }
        }

        $dryRun = (bool) ($validated['dry_run'] ?? true);

        $guids = (array) ($validated['stock_item_guids'] ?? []);

        $result = $dryRun
            ? $this->skuMappingService->previewDryRun($company, $this->stockSyncService, $guids)
            : $this->stockSyncService->syncCompany($company, $guids, false);

        if (
            $dryRun
            && $request->hasSession()
        ) {
            $request->session()->put('tally_stock_dry_run', $result);
        }

        $message = $dryRun
            ? tally_t('tally_sync::app.stock.dry-run-preview')
            : tally_t('tally_sync::app.stock.sync-completed', ['count' => count($result['affected_product_ids'])]);

        if ($request->expectsJson()) {
            return response()->json(array_merge($result, ['message' => $message]));
        }

        return back()->with('success', $message);
    }

    /**
     * Toggle catalog price sync override on the company or individual mapping (Super Admin only).
     */
    public function priceOverride(PriceOverrideRequest $request): JsonResponse|RedirectResponse
    {
        $this->requireSuperAdmin();

        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        if (! $company) {
            abort(422, 'No active Tally company selected.');
        }

        $validated = $request->validated();

        if (array_key_exists('auto_sync_price', $validated)) {
            $this->companyRepository->update([
                'auto_sync_price' => (bool) $validated['auto_sync_price'],
            ], (int) $company->id);
        }

        if (
            isset($validated['mapping_id'])
            && array_key_exists('sync_price_enabled', $validated)
        ) {
            $mapping = $this->skuMappingRepository->getModel()
                ->newQuery()
                ->where('tally_company_id', $company->id)
                ->where('id', (int) $validated['mapping_id'])
                ->first();

            if ($mapping instanceof TallySkuMapping) {
                $this->skuMappingRepository->update([
                    'sync_price_enabled' => (bool) $validated['sync_price_enabled'],
                ], (int) $mapping->id);
            }
        }

        $message = tally_t('tally_sync::app.stock.price-override-saved');

        if ($request->expectsJson()) {
            return response()->json(['updated' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }
}
