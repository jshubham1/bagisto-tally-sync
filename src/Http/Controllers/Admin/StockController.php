<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\DataGrids\StockItemDataGrid;
use OpenTally\BagistoTallySync\Models\TallyStockItem;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyGodownRepository;
use OpenTally\BagistoTallySync\Repositories\TallyStockGroupRepository;
use OpenTally\BagistoTallySync\Repositories\TallyStockItemRepository;
use OpenTally\BagistoTallySync\Services\ReportSnapshotService;

class StockController extends TallyAdminController
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected TallyStockItemRepository $stockItemRepository,
        protected TallyStockGroupRepository $stockGroupRepository,
        protected TallyGodownRepository $godownRepository,
        protected ReportSnapshotService $reportSnapshotService,
    ) {}

    /**
     * Display the Live Stock hub with smart filters and Group, Category, Godown, Batch, and Reorder tabs.
     */
    public function index(Request $request): View|JsonResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        if ($request->ajax()) {
            return datagrid(StockItemDataGrid::class)->process();
        }

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'stock');

        $tab = (string) $request->input('tab', 'items');

        if (! in_array($tab, ['items', 'groups', 'categories', 'godowns', 'batches', 'reorder'], true)) {
            $tab = 'items';
        }

        $stockFilter = (string) $request->input('stock_filter', '');

        $summary = [
            'total' => 0,
            'in_stock' => 0,
            'out_of_stock' => 0,
            'negative_stock' => 0,
        ];

        $groups = collect();
        $categories = collect();
        $godowns = collect();
        $reorderItems = collect();
        $batchSnapshot = null;

        if ($company) {
            $base = $this->stockItemRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at');

            $summary = [
                'total' => (clone $base)->count(),
                'in_stock' => (clone $base)->where('closing_qty', '>', 0)->count(),
                'out_of_stock' => (clone $base)->where('closing_qty', '=', 0)->count(),
                'negative_stock' => (clone $base)->where('closing_qty', '<', 0)->count(),
            ];

            $groups = DB::table('tally_stock_items')
                ->select([
                    DB::raw("COALESCE(stock_group_name, 'Primary') as group_name"),
                    DB::raw('COUNT(*) as item_count'),
                    DB::raw('COALESCE(SUM(closing_qty), 0) as total_qty'),
                    DB::raw('COALESCE(SUM(closing_value), 0) as total_value'),
                ])
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->groupBy([DB::raw("COALESCE(stock_group_name, 'Primary')")])
                ->orderByDesc('total_value')
                ->get();

            $categories = DB::table('tally_stock_items')
                ->select([
                    DB::raw("COALESCE(category_name, 'Uncategorized') as category_name"),
                    DB::raw('COUNT(*) as item_count'),
                    DB::raw('COALESCE(SUM(closing_qty), 0) as total_qty'),
                    DB::raw('COALESCE(SUM(closing_value), 0) as total_value'),
                ])
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->groupBy([DB::raw("COALESCE(category_name, 'Uncategorized')")])
                ->orderByDesc('total_value')
                ->get();

            $godowns = $this->godownRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->get();

            $reorderItems = (clone $base)
                ->whereNotNull('reorder_level')
                ->whereColumn('closing_qty', '<=', 'reorder_level')
                ->orderBy('closing_qty')
                ->limit(100)
                ->get();

            $batchSnapshot = $this->reportSnapshotService->getLatestSnapshot((int) $company->id, 'batch_summary');
        }

        return view('tally_sync::admin.stock.index', array_merge($chrome, [
            'tab' => $tab,
            'stockFilter' => $stockFilter,
            'summary' => $summary,
            'groups' => $groups,
            'categories' => $categories,
            'godowns' => $godowns,
            'reorderItems' => $reorderItems,
            'batchSnapshot' => $batchSnapshot,
        ]));
    }

    /**
     * Display the Item Movement Register showing inward/outward vouchers and last party rate.
     */
    public function movement(Request $request, int $itemId): View|JsonResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $item = $this->stockItemRepository->getModel()
            ->newQuery()
            ->where('tally_company_id', $company?->id ?? 0)
            ->where('id', $itemId)
            ->first();

        if (! $item instanceof TallyStockItem) {
            abort(404, 'Tally stock item not found.');
        }

        $movements = DB::table('tally_voucher_lines as tvl')
            ->join('tally_vouchers as tv', 'tv.id', '=', 'tvl.tally_voucher_id')
            ->select([
                'tv.id as voucher_id',
                'tv.voucher_date',
                'tv.voucher_type',
                'tv.voucher_type_parent',
                'tv.voucher_number',
                'tv.party_name',
                'tvl.godown_name',
                'tvl.batch_name',
                'tvl.billed_qty',
                'tvl.unit',
                'tvl.rate',
                'tvl.amount',
                'tvl.is_debit',
            ])
            ->where('tv.tally_company_id', $company->id)
            ->where('tvl.stock_item_guid', $item->tally_guid)
            ->where('tv.is_cancelled', false)
            ->where('tv.is_optional', false)
            ->whereNull('tv.deleted_in_tally_at')
            ->orderByDesc('tv.voucher_date')
            ->orderByDesc('tv.id')
            ->limit(200)
            ->get();

        if ($request->expectsJson()) {
            return response()->json([
                'item' => $item,
                'movements' => $movements,
            ]);
        }

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'stock');

        return view('tally_sync::admin.stock.movement', array_merge($chrome, [
            'item' => $item,
            'movements' => $movements,
        ]));
    }
}
