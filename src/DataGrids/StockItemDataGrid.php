<?php

namespace OpenTally\BagistoTallySync\DataGrids;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Http\Middleware\CheckCompanyPermission;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;

class StockItemDataGrid extends BaseTallyDataGrid
{
    /**
     * Primary column qualified for joined stock-item queries.
     *
     * @var string
     */
    protected $primaryColumn = 'id';

    /**
     * Default sort column for stock item listings.
     *
     * @var ?string
     */
    protected $sortColumn = 'tally_stock_items.name';

    /**
     * Default sort order for stock item listings.
     *
     * @var string
     */
    protected $sortOrder = 'asc';

    /**
     * Prepare the multi-DB query builder for live Tally stock items with RBAC scoping.
     */
    public function prepareQueryBuilder(): Builder
    {
        $companyId = $this->resolveCompanyId();

        $access = $this->resolveCompanyAccess();

        $canViewPurchaseCost = CheckCompanyPermission::canViewPurchaseCost($access);

        $allowedStockGroups = CheckCompanyPermission::allowedStockGroups($access);

        $tablePrefix = DB::getTablePrefix();

        $queryBuilder = DB::table('tally_stock_items')
            ->leftJoin('tally_sku_mappings', 'tally_sku_mappings.tally_stock_item_id', '=', 'tally_stock_items.id')
            ->select([
                'tally_stock_items.id as id',
                'tally_stock_items.name',
                'tally_stock_items.part_no',
                'tally_stock_items.stock_group_name',
                'tally_stock_items.category_name',
                'tally_stock_items.base_unit',
                'tally_stock_items.hsn_code',
                'tally_stock_items.gst_rate',
                'tally_stock_items.closing_qty',
                $canViewPurchaseCost
                    ? 'tally_stock_items.closing_rate'
                    : DB::raw('NULL as closing_rate'),
                $canViewPurchaseCost
                    ? 'tally_stock_items.closing_value'
                    : DB::raw('NULL as closing_value'),
                'tally_sku_mappings.bagisto_sku',
                'tally_sku_mappings.sync_stock_enabled',
            ])
            ->where('tally_stock_items.tally_company_id', $companyId)
            ->whereNull('tally_stock_items.deleted_in_tally_at');

        if (
            $allowedStockGroups !== null
            && $allowedStockGroups !== []
        ) {
            $lower = array_values(array_unique(array_map(static fn (string $g): string => strtolower($g), $allowedStockGroups)));

            $placeholders = implode(', ', array_fill(0, count($lower), '?'));

            $queryBuilder->whereRaw(
                "LOWER(COALESCE({$tablePrefix}tally_stock_items.stock_group_name, '')) IN ({$placeholders})",
                $lower
            );
        }

        $stockFilter = trim((string) request()->input('stock_filter', ''));

        if ($stockFilter === 'in_stock') {
            $queryBuilder->where('tally_stock_items.closing_qty', '>', 0);
        } elseif ($stockFilter === 'out_of_stock') {
            $queryBuilder->where('tally_stock_items.closing_qty', '=', 0);
        } elseif ($stockFilter === 'negative_stock') {
            $queryBuilder->where('tally_stock_items.closing_qty', '<', 0);
        } elseif ($stockFilter === 'mapped') {
            $queryBuilder->whereNotNull('tally_sku_mappings.product_id');
        } elseif ($stockFilter === 'unmapped') {
            $queryBuilder->whereNull('tally_sku_mappings.product_id');
        }

        $groupFilter = trim((string) request()->input('stock_group', ''));

        if ($groupFilter !== '') {
            $queryBuilder->where('tally_stock_items.stock_group_name', $groupFilter);
        }

        $this->addFilter('name', 'tally_stock_items.name');
        $this->addFilter('part_no', 'tally_stock_items.part_no');
        $this->addFilter('stock_group_name', 'tally_stock_items.stock_group_name');
        $this->addFilter('hsn_code', 'tally_stock_items.hsn_code');
        $this->addFilter('closing_qty', 'tally_stock_items.closing_qty');
        $this->addFilter('bagisto_sku', 'tally_sku_mappings.bagisto_sku');

        if ($canViewPurchaseCost) {
            $this->addFilter('closing_value', 'tally_stock_items.closing_value');
        }

        return $queryBuilder;
    }

    /**
     * Register localized columns for the live stock DataGrid.
     */
    public function prepareColumns(): void
    {
        $canViewPurchaseCost = CheckCompanyPermission::canViewPurchaseCost($this->resolveCompanyAccess());

        $this->addColumn([
            'index' => 'name',
            'columnName' => 'tally_stock_items.name',
            'label' => tally_t('tally_sync::app.stock.col-name'),
            'type' => 'string',
            'searchable' => true,
            'sortable' => true,
            'filterable' => true,
        ]);

        $this->addColumn([
            'index' => 'part_no',
            'columnName' => 'tally_stock_items.part_no',
            'label' => tally_t('tally_sync::app.stock.col-part-no'),
            'type' => 'string',
            'searchable' => true,
            'sortable' => true,
            'filterable' => true,
        ]);

        $this->addColumn([
            'index' => 'stock_group_name',
            'columnName' => 'tally_stock_items.stock_group_name',
            'label' => tally_t('tally_sync::app.stock.col-group'),
            'type' => 'string',
            'searchable' => true,
            'sortable' => true,
            'filterable' => true,
        ]);

        $this->addColumn([
            'index' => 'hsn_code',
            'columnName' => 'tally_stock_items.hsn_code',
            'label' => tally_t('tally_sync::app.stock.col-hsn'),
            'type' => 'string',
            'searchable' => true,
            'closure' => static function ($row): string {
                $hsn = $row->hsn_code ? e((string) $row->hsn_code) : '—';

                $gst = $row->gst_rate !== null ? ' · '.rtrim(rtrim((string) $row->gst_rate, '0'), '.').'%' : '';

                return '<span class="font-mono text-xs">'.$hsn.$gst.'</span>';
            },
        ]);

        $this->addColumn([
            'index' => 'closing_qty',
            'columnName' => 'tally_stock_items.closing_qty',
            'label' => tally_t('tally_sync::app.stock.col-qty'),
            'type' => 'decimal',
            'sortable' => true,
            'filterable' => true,
            'closure' => static function ($row): string {
                $qty = (float) $row->closing_qty;

                $cls = $qty < 0
                    ? 'label-canceled'
                    : ($qty === 0.0 ? 'label-pending' : 'label-active');

                $unit = $row->base_unit ? ' '.e((string) $row->base_unit) : '';

                return '<span class="'.$cls.'">'.e(rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.')).$unit.'</span>';
            },
        ]);

        $this->addColumn([
            'index' => 'closing_value',
            'columnName' => 'tally_stock_items.closing_value',
            'label' => tally_t('tally_sync::app.stock.col-value'),
            'type' => 'decimal',
            'sortable' => $canViewPurchaseCost,
            'closure' => static function ($row) use ($canViewPurchaseCost): string {
                if (
                    ! $canViewPurchaseCost
                    || $row->closing_value === null
                ) {
                    return '<span class="text-xs text-gray-400">Restricted</span>';
                }

                return '<span class="font-mono font-semibold">'.e(PaiseFormatter::formatInrDecimal((string) $row->closing_value)).'</span>';
            },
        ]);

        $this->addColumn([
            'index' => 'bagisto_sku',
            'columnName' => 'tally_sku_mappings.bagisto_sku',
            'label' => tally_t('tally_sync::app.stock.col-mapped-sku'),
            'type' => 'string',
            'searchable' => true,
            'closure' => static function ($row): string {
                if (! $row->bagisto_sku) {
                    return '<span class="text-xs text-gray-400">—</span>';
                }

                $badge = (bool) $row->sync_stock_enabled ? 'label-active' : 'label-pending';

                return '<span class="'.$badge.' font-mono">'.e((string) $row->bagisto_sku).'</span>';
            },
        ]);
    }

    /**
     * Register the Item Movement Register drill-down action for each stock item.
     */
    public function prepareActions(): void
    {
        if (bouncer()->hasPermission('tally_sync.stock')) {
            $this->addAction([
                'icon' => 'icon-view',
                'title' => tally_t('tally_sync::app.stock.movement-title'),
                'method' => 'GET',
                'url' => static fn ($row): string => route('admin.tally_sync.stock.movement', $row->id),
            ]);
        }
    }
}
