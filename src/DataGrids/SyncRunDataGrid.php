<?php

namespace OpenTally\BagistoTallySync\DataGrids;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class SyncRunDataGrid extends BaseTallyDataGrid
{
    /**
     * Default sort column for connector sync batch history.
     *
     * @var ?string
     */
    protected $sortColumn = 'tally_sync_runs.id';

    /**
     * Prepare the multi-DB query builder for company sync run batches.
     */
    public function prepareQueryBuilder(): Builder
    {
        $queryBuilder = DB::table('tally_sync_runs')
            ->select([
                'tally_sync_runs.id',
                'tally_sync_runs.run_type',
                'tally_sync_runs.status',
                'tally_sync_runs.chunk_index',
                'tally_sync_runs.total_chunks',
                'tally_sync_runs.rows_received',
                'tally_sync_runs.rows_upserted',
                'tally_sync_runs.rows_deleted',
                'tally_sync_runs.duration_ms',
                'tally_sync_runs.error_summary',
                'tally_sync_runs.created_at',
            ])
            ->where('tally_sync_runs.tally_company_id', $this->resolveCompanyId());

        $this->addFilter('run_type', 'tally_sync_runs.run_type');
        $this->addFilter('status', 'tally_sync_runs.status');

        return $queryBuilder;
    }

    /**
     * Register localized columns for the sync batch history DataGrid.
     */
    public function prepareColumns(): void
    {
        $this->addColumn([
            'index' => 'run_type',
            'label' => tally_t('tally_sync::app.vouchers.col-type'),
            'type' => 'string',
            'sortable' => true,
            'filterable' => true,
        ]);

        $this->addColumn([
            'index' => 'status',
            'label' => tally_t('tally_sync::app.common.status'),
            'type' => 'string',
            'sortable' => true,
            'filterable' => true,
            'closure' => static function ($row): string {
                $status = (string) $row->status;

                $cls = $status === 'completed'
                    ? 'label-active'
                    : ($status === 'failed' ? 'label-canceled' : 'label-pending');

                return '<span class="'.$cls.'">'.e(strtoupper($status)).'</span>';
            },
        ]);

        $this->addColumn([
            'index' => 'rows_upserted',
            'label' => 'Upserted',
            'type' => 'integer',
            'sortable' => true,
        ]);

        $this->addColumn([
            'index' => 'rows_deleted',
            'label' => 'Deleted',
            'type' => 'integer',
            'sortable' => true,
        ]);

        $this->addColumn([
            'index' => 'duration_ms',
            'label' => tally_t('tally_sync::app.audit.col-duration'),
            'type' => 'integer',
            'sortable' => true,
        ]);

        $this->addColumn([
            'index' => 'created_at',
            'label' => tally_t('tally_sync::app.audit.col-created'),
            'type' => 'datetime',
            'sortable' => true,
        ]);
    }
}
