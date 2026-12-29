<?php

namespace OpenTally\BagistoTallySync\DataGrids;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Http\Middleware\CheckCompanyPermission;
use OpenTally\BagistoTallySync\Support\SignPresenter;

class LedgerDataGrid extends BaseTallyDataGrid
{
    /**
     * Default sort column for party ledger listings.
     *
     * @var ?string
     */
    protected $sortColumn = 'tally_ledgers.name';

    /**
     * Default sort order for party ledger listings.
     *
     * @var string
     */
    protected $sortOrder = 'asc';

    /**
     * Prepare the multi-DB query builder for synced Tally party ledgers with RBAC scoping.
     */
    public function prepareQueryBuilder(): Builder
    {
        $tablePrefix = DB::getTablePrefix();

        $allowedGroups = CheckCompanyPermission::allowedLedgerGroups($this->resolveCompanyAccess());

        $queryBuilder = DB::table('tally_ledgers')
            ->select([
                'tally_ledgers.id',
                'tally_ledgers.tally_guid',
                'tally_ledgers.name',
                'tally_ledgers.parent_group',
                'tally_ledgers.primary_group',
                'tally_ledgers.gstin',
                'tally_ledgers.mobile',
                'tally_ledgers.closing_balance',
                'tally_ledgers.is_favourite',
            ])
            ->where('tally_ledgers.tally_company_id', $this->resolveCompanyId())
            ->whereNull('tally_ledgers.deleted_in_tally_at');

        if (
            $allowedGroups !== null
            && $allowedGroups !== []
        ) {
            $lower = array_values(array_unique(array_map(static fn (string $g): string => strtolower($g), $allowedGroups)));

            $placeholders = implode(', ', array_fill(0, count($lower), '?'));

            $queryBuilder->where(static function ($query) use ($tablePrefix, $placeholders, $lower): void {
                $query->whereRaw("LOWER(COALESCE({$tablePrefix}tally_ledgers.parent_group, '')) IN ({$placeholders})", $lower)
                    ->orWhereRaw("LOWER(COALESCE({$tablePrefix}tally_ledgers.primary_group, '')) IN ({$placeholders})", $lower);
            });
        }

        $group = trim((string) request()->input('primary_group', ''));

        if ($group !== '') {
            $queryBuilder->where('tally_ledgers.primary_group', $group);
        }

        if (request()->boolean('favourites_only')) {
            $queryBuilder->where('tally_ledgers.is_favourite', true);
        }

        $this->addFilter('name', 'tally_ledgers.name');
        $this->addFilter('parent_group', 'tally_ledgers.parent_group');
        $this->addFilter('gstin', 'tally_ledgers.gstin');
        $this->addFilter('mobile', 'tally_ledgers.mobile');
        $this->addFilter('closing_balance', 'tally_ledgers.closing_balance');

        return $queryBuilder;
    }

    /**
     * Register localized columns for the party ledger DataGrid.
     */
    public function prepareColumns(): void
    {
        $this->addColumn([
            'index' => 'name',
            'label' => tally_t('tally_sync::app.parties.col-name'),
            'type' => 'string',
            'searchable' => true,
            'sortable' => true,
            'filterable' => true,
            'closure' => static function ($row): string {
                $star = (bool) $row->is_favourite ? '<span class="mr-1 text-amber-500">&#9733;</span>' : '';

                return $star.'<span class="font-semibold">'.e((string) $row->name).'</span>';
            },
        ]);

        $this->addColumn([
            'index' => 'parent_group',
            'label' => tally_t('tally_sync::app.parties.col-group'),
            'type' => 'string',
            'searchable' => true,
            'sortable' => true,
            'filterable' => true,
        ]);

        $this->addColumn([
            'index' => 'gstin',
            'label' => tally_t('tally_sync::app.parties.col-gstin'),
            'type' => 'string',
            'searchable' => true,
            'filterable' => true,
        ]);

        $this->addColumn([
            'index' => 'mobile',
            'label' => tally_t('tally_sync::app.parties.col-mobile'),
            'type' => 'string',
            'searchable' => true,
        ]);

        $this->addColumn([
            'index' => 'closing_balance',
            'label' => tally_t('tally_sync::app.parties.col-balance'),
            'type' => 'decimal',
            'sortable' => true,
            'closure' => static function ($row): string {
                $display = SignPresenter::presentFromDecimal((string) $row->closing_balance);

                $cls = SignPresenter::isDebit((string) $row->closing_balance)
                    ? 'text-emerald-700 dark:text-emerald-400'
                    : 'text-rose-700 dark:text-rose-400';

                return '<span class="font-mono font-bold '.$cls.'">'.e($display).'</span>';
            },
        ]);
    }

    /**
     * Register Party 360 profile and statement PDF actions for each ledger row.
     */
    public function prepareActions(): void
    {
        if (bouncer()->hasPermission('tally_sync.parties')) {
            $this->addAction([
                'icon' => 'icon-view',
                'title' => tally_t('tally_sync::app.common.view'),
                'method' => 'GET',
                'url' => static fn ($row): string => route('admin.tally_sync.parties.view', $row->id),
            ]);

            $this->addAction([
                'icon' => 'icon-export',
                'title' => tally_t('tally_sync::app.parties.statement-pdf'),
                'method' => 'GET',
                'url' => static fn ($row): string => route('admin.tally_sync.parties.statement', $row->id),
            ]);
        }
    }
}
