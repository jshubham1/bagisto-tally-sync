<?php

namespace OpenTally\BagistoTallySync\DataGrids;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class BackupDataGrid extends BaseTallyDataGrid
{
    /**
     * Default sort column for encrypted backup snapshot listings.
     *
     * @var ?string
     */
    protected $sortColumn = 'tally_backup_snapshots.id';

    /**
     * Prepare the multi-DB query builder for company encrypted cloud backup snapshots.
     */
    public function prepareQueryBuilder(): Builder
    {
        $queryBuilder = DB::table('tally_backup_snapshots')
            ->select([
                'tally_backup_snapshots.id',
                'tally_backup_snapshots.backup_uuid',
                'tally_backup_snapshots.status',
                'tally_backup_snapshots.snapshot_method',
                'tally_backup_snapshots.retention_tier',
                'tally_backup_snapshots.is_pinned',
                'tally_backup_snapshots.pin_label',
                'tally_backup_snapshots.encrypted_bytes',
                'tally_backup_snapshots.file_count',
                'tally_backup_snapshots.company_folder_number',
                'tally_backup_snapshots.ciphertext_sha256',
                'tally_backup_snapshots.created_at',
            ])
            ->where('tally_backup_snapshots.tally_company_id', $this->resolveCompanyId());

        $this->addFilter('backup_uuid', 'tally_backup_snapshots.backup_uuid');
        $this->addFilter('status', 'tally_backup_snapshots.status');
        $this->addFilter('snapshot_method', 'tally_backup_snapshots.snapshot_method');
        $this->addFilter('retention_tier', 'tally_backup_snapshots.retention_tier');

        return $queryBuilder;
    }

    /**
     * Register localized columns for the encrypted backup snapshots DataGrid.
     */
    public function prepareColumns(): void
    {
        $this->addColumn([
            'index' => 'backup_uuid',
            'label' => tally_t('tally_sync::app.backups.col-uuid'),
            'type' => 'string',
            'searchable' => true,
            'closure' => static function ($row): string {
                $short = substr((string) $row->backup_uuid, 0, 8);

                $pin = (bool) $row->is_pinned
                    ? ' <span class="label-active">'.e((string) ($row->pin_label ?: 'PINNED')).'</span>'
                    : '';

                return '<span class="font-mono font-semibold">'.e($short).'</span>'.$pin;
            },
        ]);

        $this->addColumn([
            'index' => 'snapshot_method',
            'label' => tally_t('tally_sync::app.backups.col-method'),
            'type' => 'string',
            'sortable' => true,
            'filterable' => true,
            'closure' => static function ($row): string {
                $label = match ((string) $row->snapshot_method) {
                    'vss' => tally_t('tally_sync::app.backups.method-vss'),
                    'quiescent_verified' => tally_t('tally_sync::app.backups.method-quiescent'),
                    default => tally_t('tally_sync::app.backups.method-offline'),
                };

                return '<span class="font-medium">'.e($label).'</span>';
            },
        ]);

        $this->addColumn([
            'index' => 'retention_tier',
            'label' => tally_t('tally_sync::app.backups.col-tier'),
            'type' => 'string',
            'sortable' => true,
            'filterable' => true,
        ]);

        $this->addColumn([
            'index' => 'encrypted_bytes',
            'label' => tally_t('tally_sync::app.backups.col-size'),
            'type' => 'integer',
            'sortable' => true,
            'closure' => static function ($row): string {
                $bytes = (int) $row->encrypted_bytes;

                if ($bytes >= 1048576) {
                    return number_format($bytes / 1048576, 2).' MB';
                }

                return number_format(max(1, $bytes) / 1024, 1).' KB';
            },
        ]);

        $this->addColumn([
            'index' => 'status',
            'label' => tally_t('tally_sync::app.common.status'),
            'type' => 'string',
            'sortable' => true,
            'filterable' => true,
            'closure' => static function ($row): string {
                $status = (string) $row->status;

                if ($status === 'verified') {
                    return '<span class="label-active">'.e(tally_t('tally_sync::app.backups.verified-badge')).'</span>';
                }

                $cls = $status === 'failed' ? 'label-canceled' : 'label-pending';

                return '<span class="'.$cls.'">'.e(strtoupper($status)).'</span>';
            },
        ]);

        $this->addColumn([
            'index' => 'created_at',
            'label' => tally_t('tally_sync::app.backups.col-created'),
            'type' => 'datetime',
            'sortable' => true,
        ]);
    }

    /**
     * Register backup archive download actions for verified snapshots.
     */
    public function prepareActions(): void
    {
        if (bouncer()->hasPermission('tally_sync.backups')) {
            $this->addAction([
                'icon' => 'icon-export',
                'title' => tally_t('tally_sync::app.common.download'),
                'method' => 'GET',
                'url' => static fn ($row): string => route('admin.tally_sync.backups.download', $row->backup_uuid),
            ]);
        }
    }
}
