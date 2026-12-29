<?php

namespace OpenTally\BagistoTallySync\DataGrids;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class AuditLogDataGrid extends BaseTallyDataGrid
{
    /**
     * Default sort column for immutable write audit log listings.
     *
     * @var ?string
     */
    protected $sortColumn = 'tally_write_audit_logs.id';

    /**
     * Prepare the multi-DB query builder omitting encrypted XML columns from grid output.
     */
    public function prepareQueryBuilder(): Builder
    {
        $queryBuilder = DB::table('tally_write_audit_logs')
            ->select([
                'tally_write_audit_logs.id',
                'tally_write_audit_logs.action_type',
                'tally_write_audit_logs.posting_mode',
                'tally_write_audit_logs.remote_id',
                'tally_write_audit_logs.tally_guid',
                'tally_write_audit_logs.readback_verdict',
                'tally_write_audit_logs.error_code',
                'tally_write_audit_logs.duration_ms',
                'tally_write_audit_logs.created_at',
            ])
            ->where('tally_write_audit_logs.tally_company_id', $this->resolveCompanyId());

        $this->addFilter('action_type', 'tally_write_audit_logs.action_type');
        $this->addFilter('posting_mode', 'tally_write_audit_logs.posting_mode');
        $this->addFilter('remote_id', 'tally_write_audit_logs.remote_id');
        $this->addFilter('readback_verdict', 'tally_write_audit_logs.readback_verdict');

        return $queryBuilder;
    }

    /**
     * Register localized columns for the immutable write audit log DataGrid.
     */
    public function prepareColumns(): void
    {
        $this->addColumn([
            'index' => 'action_type',
            'label' => tally_t('tally_sync::app.audit.col-action'),
            'type' => 'string',
            'searchable' => true,
            'sortable' => true,
            'filterable' => true,
        ]);

        $this->addColumn([
            'index' => 'posting_mode',
            'label' => tally_t('tally_sync::app.audit.col-mode'),
            'type' => 'string',
            'sortable' => true,
            'filterable' => true,
        ]);

        $this->addColumn([
            'index' => 'remote_id',
            'label' => tally_t('tally_sync::app.audit.col-remote-id'),
            'type' => 'string',
            'searchable' => true,
        ]);

        $this->addColumn([
            'index' => 'readback_verdict',
            'label' => tally_t('tally_sync::app.audit.col-verdict'),
            'type' => 'string',
            'sortable' => true,
            'filterable' => true,
            'closure' => static function ($row): string {
                $verdict = (string) $row->readback_verdict;

                $cls = in_array($verdict, ['confirmed', 'cancelled_verified'], true)
                    ? 'label-active'
                    : 'label-canceled';

                return '<span class="'.$cls.'">'.e(strtoupper($verdict)).'</span>';
            },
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
