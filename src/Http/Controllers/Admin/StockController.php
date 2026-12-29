<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\DataGrids\StockItemDataGrid;
use OpenTally\BagistoTallySync\Http\Middleware\CheckCompanyPermission;
use OpenTally\BagistoTallySync\Models\TallyStockItem;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyGodownRepository;
use OpenTally\BagistoTallySync\Repositories\TallyStockGroupRepository;
use OpenTally\BagistoTallySync\Repositories\TallyStockItemRepository;
use OpenTally\BagistoTallySync\Services\PdfRendererService;
use OpenTally\BagistoTallySync\Services\ReportSnapshotService;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;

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
        protected PdfRendererService $pdfRendererService,
    ) {}

    /**
     * Display the Live Stock hub with smart filters, aggregated Godown totals, and RBAC scoping.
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

        $access = CheckCompanyPermission::resolveActiveAccess($request);

        $canViewPurchaseCost = CheckCompanyPermission::canViewPurchaseCost($access);

        $allowedStockGroups = CheckCompanyPermission::allowedStockGroups($access);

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
        $batchStructured = null;

        if ($company) {
            $base = $this->stockItemRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at');

            $this->applyAllowedStockGroupsEloquent($base, $allowedStockGroups);

            $summary = [
                'total' => (clone $base)->count(),
                'in_stock' => (clone $base)->where('closing_qty', '>', 0)->count(),
                'out_of_stock' => (clone $base)->where('closing_qty', '=', 0)->count(),
                'negative_stock' => (clone $base)->where('closing_qty', '<', 0)->count(),
            ];

            $groupsQuery = DB::table('tally_stock_items')
                ->select([
                    DB::raw("COALESCE(stock_group_name, 'Primary') as group_name"),
                    DB::raw('COUNT(*) as item_count'),
                    DB::raw('COALESCE(SUM(closing_qty), 0) as total_qty'),
                    DB::raw('COALESCE(SUM(closing_value), 0) as total_value'),
                ])
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->groupBy([DB::raw("COALESCE(stock_group_name, 'Primary')")])
                ->orderByDesc('total_value');

            $this->applyAllowedStockGroupsQuery($groupsQuery, $allowedStockGroups);

            $groups = $groupsQuery->get()->map(static function ($row) use ($canViewPurchaseCost): object {
                if (! $canViewPurchaseCost) {
                    $row->total_value = null;
                }

                return $row;
            });

            $categoriesQuery = DB::table('tally_stock_items')
                ->select([
                    DB::raw("COALESCE(category_name, 'Uncategorized') as category_name"),
                    DB::raw('COUNT(*) as item_count'),
                    DB::raw('COALESCE(SUM(closing_qty), 0) as total_qty'),
                    DB::raw('COALESCE(SUM(closing_value), 0) as total_value'),
                ])
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->groupBy([DB::raw("COALESCE(category_name, 'Uncategorized')")])
                ->orderByDesc('total_value');

            $this->applyAllowedStockGroupsQuery($categoriesQuery, $allowedStockGroups);

            $categories = $categoriesQuery->get()->map(static function ($row) use ($canViewPurchaseCost): object {
                if (! $canViewPurchaseCost) {
                    $row->total_value = null;
                }

                return $row;
            });

            $godownModels = $this->godownRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->get();

            $stockItemsForGodowns = (clone $base)
                ->get(['id', 'closing_qty', 'closing_rate', 'closing_value', 'godown_balances_json']);

            $godowns = $this->aggregateGodownBalances($godownModels, $stockItemsForGodowns, $canViewPurchaseCost);

            $reorderItems = (clone $base)
                ->whereNotNull('reorder_level')
                ->whereColumn('closing_qty', '<=', 'reorder_level')
                ->orderBy('closing_qty')
                ->limit(100)
                ->get()
                ->map(static function (TallyStockItem $item) use ($canViewPurchaseCost): TallyStockItem {
                    if (! $canViewPurchaseCost) {
                        $item->setAttribute('standard_cost', null);
                        $item->setAttribute('closing_rate', null);
                        $item->setAttribute('closing_value', null);
                    }

                    return $item;
                });

            $batchSnapshot = $this->reportSnapshotService->getLatestSnapshot((int) $company->id, 'batch_summary');

            if ($batchSnapshot !== null) {
                $batchStructured = $this->pdfRendererService->normalizeReportTables('batch_summary', [
                    'mode' => 'snapshot',
                    'snapshot' => $batchSnapshot,
                ]);
            }
        }

        if ($request->expectsJson()) {
            return response()->json([
                'tab' => $tab,
                'can_view_purchase_cost' => $canViewPurchaseCost,
                'summary' => $summary,
                'groups' => $groups,
                'categories' => $categories,
                'godowns' => $godowns,
                'reorder_items' => $reorderItems,
            ]);
        }

        return view('tally_sync::admin.stock.index', array_merge($chrome, [
            'tab' => $tab,
            'stockFilter' => $stockFilter,
            'canViewPurchaseCost' => $canViewPurchaseCost,
            'summary' => $summary,
            'groups' => $groups,
            'categories' => $categories,
            'godowns' => $godowns,
            'reorderItems' => $reorderItems,
            'batchSnapshot' => $batchSnapshot,
            'batchStructured' => $batchStructured,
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

        $access = CheckCompanyPermission::resolveActiveAccess($request);

        $allowedStockGroups = CheckCompanyPermission::allowedStockGroups($access);

        if (! CheckCompanyPermission::matchesAllowedGroup($allowedStockGroups, [$item->stock_group_name])) {
            abort(403, 'You do not have access to this stock group.');
        }

        $canViewPurchaseCost = CheckCompanyPermission::canViewPurchaseCost($access);

        if (! $canViewPurchaseCost) {
            $item->setAttribute('standard_cost', null);
            $item->setAttribute('closing_rate', null);
            $item->setAttribute('closing_value', null);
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
            ->get()
            ->map(static function ($row) use ($canViewPurchaseCost): object {
                if (
                    ! $canViewPurchaseCost
                    && in_array((string) ($row->voucher_type_parent ?? ''), ['purchase', 'purchase_order', 'receipt_note', 'debit_note'], true)
                ) {
                    $row->rate = null;
                    $row->amount = null;
                }

                return $row;
            });

        if ($request->expectsJson()) {
            return response()->json([
                'item' => $item,
                'movements' => $movements,
                'can_view_purchase_cost' => $canViewPurchaseCost,
            ]);
        }

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'stock');

        return view('tally_sync::admin.stock.movement', array_merge($chrome, [
            'item' => $item,
            'movements' => $movements,
            'canViewPurchaseCost' => $canViewPurchaseCost,
        ]));
    }

    /**
     * Aggregate per-godown item counts, closing quantities, and closing values from stock items.
     */
    protected function aggregateGodownBalances(
        Collection $godownModels,
        Collection $stockItems,
        bool $canViewPurchaseCost,
    ): Collection {
        $statsByKey = [];

        $guidToKey = [];

        $nameToKey = [];

        foreach ($godownModels as $godown) {
            $key = 'id:'.(int) $godown->id;

            $statsByKey[$key] = [
                'item_count' => 0,
                'total_qty' => 0.0,
                'total_value_paise' => 0,
            ];

            if (is_string($godown->tally_guid) && trim($godown->tally_guid) !== '') {
                $guidToKey[strtolower(trim($godown->tally_guid))] = $key;
            }

            if (is_string($godown->name) && trim($godown->name) !== '') {
                $nameToKey[strtolower(trim($godown->name))] = $key;
            }
        }

        foreach ($stockItems as $item) {
            $balances = is_array($item->godown_balances_json) ? $item->godown_balances_json : [];

            if ($balances === []) {
                continue;
            }

            $itemClosingQty = (float) $item->closing_qty;

            $itemClosingRate = (float) $item->closing_rate;

            $itemClosingValue = (float) $item->closing_value;

            $unitRate = $itemClosingRate > 0.0
                ? $itemClosingRate
                : (abs($itemClosingQty) > 0.00001 ? ($itemClosingValue / $itemClosingQty) : 0.0);

            foreach ($balances as $rawKey => $entry) {
                $guid = '';

                $name = '';

                $qty = 0.0;

                $entryValuePaise = null;

                if (is_array($entry)) {
                    $guid = strtolower(trim((string) ($entry['godown_guid'] ?? '')));

                    $name = strtolower(trim((string) ($entry['godown_name'] ?? $entry['name'] ?? (is_string($rawKey) ? $rawKey : ''))));

                    $qty = (float) ($entry['closing_qty'] ?? $entry['qty'] ?? 0);

                    if (array_key_exists('closing_value_paise', $entry) && $entry['closing_value_paise'] !== null) {
                        $entryValuePaise = (int) $entry['closing_value_paise'];
                    } elseif (array_key_exists('closing_value', $entry) && $entry['closing_value'] !== null) {
                        $entryValuePaise = PaiseFormatter::fromDecimal((string) $entry['closing_value']);
                    } elseif (array_key_exists('value', $entry) && $entry['value'] !== null) {
                        $entryValuePaise = PaiseFormatter::fromDecimal((string) $entry['value']);
                    } elseif (array_key_exists('amount', $entry) && $entry['amount'] !== null) {
                        $entryValuePaise = PaiseFormatter::fromDecimal((string) $entry['amount']);
                    }
                } else {
                    $name = strtolower(trim((string) $rawKey));

                    $qty = (float) $entry;
                }

                $matchedKey = null;

                if (
                    $guid !== ''
                    && isset($guidToKey[$guid])
                ) {
                    $matchedKey = $guidToKey[$guid];
                } elseif (
                    $name !== ''
                    && isset($nameToKey[$name])
                ) {
                    $matchedKey = $nameToKey[$name];
                }

                if ($matchedKey === null) {
                    continue;
                }

                if ($entryValuePaise === null) {
                    $entryValuePaise = (int) round($qty * $unitRate * 100);
                }

                if (abs($qty) > 0.00001) {
                    $statsByKey[$matchedKey]['item_count']++;
                }

                $statsByKey[$matchedKey]['total_qty'] += $qty;
                $statsByKey[$matchedKey]['total_value_paise'] += $entryValuePaise;
            }
        }

        return $godownModels->map(static function ($godown) use ($statsByKey, $canViewPurchaseCost) {
            $key = 'id:'.(int) $godown->id;

            $stats = $statsByKey[$key] ?? ['item_count' => 0, 'total_qty' => 0.0, 'total_value_paise' => 0];

            $godown->setAttribute('item_count', (int) $stats['item_count']);
            $godown->setAttribute('total_qty', number_format((float) $stats['total_qty'], 4, '.', ''));

            if ($canViewPurchaseCost) {
                $godown->setAttribute('total_value_paise', (int) $stats['total_value_paise']);
                $godown->setAttribute('total_value', PaiseFormatter::toDecimal((int) $stats['total_value_paise']));
                $godown->setAttribute('total_value_formatted', PaiseFormatter::formatInr((int) $stats['total_value_paise']));
            } else {
                $godown->setAttribute('total_value_paise', null);
                $godown->setAttribute('total_value', null);
                $godown->setAttribute('total_value_formatted', 'Restricted');
            }

            return $godown;
        });
    }

    /**
     * Scope an Eloquent stock-item query to allowed stock groups when restricted by RBAC.
     *
     * @param  array<int, string>|null  $allowedStockGroups
     */
    protected function applyAllowedStockGroupsEloquent(EloquentBuilder $query, ?array $allowedStockGroups): void
    {
        if (
            $allowedStockGroups === null
            || $allowedStockGroups === []
        ) {
            return;
        }

        $lower = array_values(array_unique(array_map(static fn (string $g): string => strtolower($g), $allowedStockGroups)));

        $placeholders = implode(', ', array_fill(0, count($lower), '?'));

        $query->whereRaw("LOWER(COALESCE(stock_group_name, '')) IN ({$placeholders})", $lower);
    }

    /**
     * Scope a Query Builder stock-item query to allowed stock groups when restricted by RBAC.
     *
     * @param  array<int, string>|null  $allowedStockGroups
     */
    protected function applyAllowedStockGroupsQuery(QueryBuilder $query, ?array $allowedStockGroups): void
    {
        if (
            $allowedStockGroups === null
            || $allowedStockGroups === []
        ) {
            return;
        }

        $lower = array_values(array_unique(array_map(static fn (string $g): string => strtolower($g), $allowedStockGroups)));

        $placeholders = implode(', ', array_fill(0, count($lower), '?'));

        $query->whereRaw("LOWER(COALESCE(stock_group_name, '')) IN ({$placeholders})", $lower);
    }
}
