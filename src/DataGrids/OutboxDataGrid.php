<?php

namespace OpenTally\BagistoTallySync\DataGrids;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class OutboxDataGrid extends BaseTallyDataGrid
{
    /**
     * Default sort column for outbox approval and sync queue listings.
     *
     * @var ?string
     */
    protected $sortColumn = 'tally_outbox_jobs.id';

    /**
     * Prepare the multi-DB query builder for company outbox jobs.
     */
    public function prepareQueryBuilder(): Builder
    {
        $queryBuilder = DB::table('tally_outbox_jobs')
            ->select([
                'tally_outbox_jobs.id',
                'tally_outbox_jobs.entity_type',
                'tally_outbox_jobs.posting_mode',
                'tally_outbox_jobs.voucher_date',
                'tally_outbox_jobs.remote_id',
                'tally_outbox_jobs.status',
                'tally_outbox_jobs.attempts',
                'tally_outbox_jobs.max_attempts',
                'tally_outbox_jobs.tally_voucher_number',
                'tally_outbox_jobs.error_code',
                'tally_outbox_jobs.error_message',
                'tally_outbox_jobs.created_at',
            ])
            ->where('tally_outbox_jobs.tally_company_id', $this->resolveCompanyId());

        $statusFilter = trim((string) request()->input('status', ''));

        if ($statusFilter !== '') {
            $queryBuilder->where('tally_outbox_jobs.status', $statusFilter);
        }

        $this->addFilter('entity_type', 'tally_outbox_jobs.entity_type');
        $this->addFilter('posting_mode', 'tally_outbox_jobs.posting_mode');
        $this->addFilter('status', 'tally_outbox_jobs.status');
        $this->addFilter('remote_id', 'tally_outbox_jobs.remote_id');

        return $queryBuilder;
    }

    /**
     * Register localized columns for the Maker-Checker outbox DataGrid.
     */
    public function prepareColumns(): void
    {
        $this->addColumn([
            'index' => 'id',
            'label' => '#',
            'type' => 'integer',
            'sortable' => true,
        ]);

        $this->addColumn([
            'index' => 'entity_type',
            'label' => tally_t('tally_sync::app.vouchers.col-type'),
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
            'index' => 'voucher_date',
            'label' => tally_t('tally_sync::app.vouchers.col-date'),
            'type' => 'date',
            'sortable' => true,
        ]);

        $this->addColumn([
            'index' => 'status',
            'label' => tally_t('tally_sync::app.common.status'),
            'type' => 'string',
            'sortable' => true,
            'filterable' => true,
            'closure' => static function ($row): string {
                $status = (string) $row->status;

                $label = tally_t("tally_sync::app.vouchers.statuses.{$status}");

                $badge = match ($status) {
                    'confirmed' => 'label-active',
                    'rejected', 'failed', 'dead_letter', 'mismatch' => 'label-canceled',
                    default => 'label-pending',
                };

                return '<span class="'.$badge.'">'.e($label).'</span>';
            },
        ]);

        $this->addColumn([
            'index' => 'remote_id',
            'label' => tally_t('tally_sync::app.audit.col-remote-id'),
            'type' => 'string',
            'searchable' => true,
        ]);

        $this->addColumn([
            'index' => 'created_at',
            'label' => tally_t('tally_sync::app.audit.col-created'),
            'type' => 'datetime',
            'sortable' => true,
        ]);
    }
}
