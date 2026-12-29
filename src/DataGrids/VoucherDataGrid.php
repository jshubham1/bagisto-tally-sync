<?php

namespace OpenTally\BagistoTallySync\DataGrids;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Http\Middleware\CheckCompanyPermission;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;

class VoucherDataGrid extends BaseTallyDataGrid
{
    /**
     * Default sort column for voucher listings.
     *
     * @var ?string
     */
    protected $sortColumn = 'tally_vouchers.voucher_date';

    /**
     * Prepare the multi-DB query builder for synced Tally vouchers with smart status and RBAC filters.
     */
    public function prepareQueryBuilder(): Builder
    {
        $companyId = $this->resolveCompanyId();

        $access = $this->resolveCompanyAccess();

        $canViewPurchaseCost = CheckCompanyPermission::canViewPurchaseCost($access);

        $allowedReadTypes = CheckCompanyPermission::allowedVoucherTypesForAction($access, 'read');

        $tablePrefix = DB::getTablePrefix();

        $today = now('Asia/Kolkata')->format('Y-m-d');

        $amountSelect = $canViewPurchaseCost
            ? 'tally_vouchers.total_amount'
            : DB::raw("CASE WHEN {$tablePrefix}tally_vouchers.voucher_type_parent IN ('purchase','purchase_order','receipt_note','debit_note') THEN NULL ELSE {$tablePrefix}tally_vouchers.total_amount END AS total_amount");

        $queryBuilder = DB::table('tally_vouchers')
            ->select([
                'tally_vouchers.id',
                'tally_vouchers.voucher_date',
                'tally_vouchers.voucher_number',
                'tally_vouchers.voucher_type',
                'tally_vouchers.voucher_type_parent',
                'tally_vouchers.party_name',
                'tally_vouchers.party_gstin',
                $amountSelect,
                'tally_vouchers.is_optional',
                'tally_vouchers.is_cancelled',
                'tally_vouchers.shared_at',
                'tally_vouchers.share_count',
                'tally_vouchers.remote_id',
            ])
            ->selectRaw(
                "CASE WHEN {$tablePrefix}tally_vouchers.voucher_number IS NOT NULL THEN {$tablePrefix}tally_vouchers.voucher_number ELSE "
                .db_grammar()->castToString("{$tablePrefix}tally_vouchers.id").' END AS display_number'
            )
            ->where('tally_vouchers.tally_company_id', $companyId)
            ->whereNull('tally_vouchers.deleted_in_tally_at');

        if ($allowedReadTypes !== null) {
            if ($allowedReadTypes === []) {
                $queryBuilder->whereRaw('1 = 0');
            } else {
                $queryBuilder->whereIn('tally_vouchers.voucher_type_parent', $allowedReadTypes);
            }
        }

        $statusFilter = trim((string) request()->input('status_filter', ''));

        if ($statusFilter === 'optional') {
            $queryBuilder->where('tally_vouchers.is_optional', true);
        } elseif ($statusFilter === 'cancelled') {
            $queryBuilder->where('tally_vouchers.is_cancelled', true);
        } elseif ($statusFilter === 'shared') {
            $queryBuilder->whereNotNull('tally_vouchers.shared_at');
        } elseif ($statusFilter === 'not_shared') {
            $queryBuilder->whereNull('tally_vouchers.shared_at');
        } elseif ($statusFilter === 'unpaid') {
            $queryBuilder->whereExists(static function ($sub) use ($companyId): void {
                $sub->select(DB::raw('1'))
                    ->from('tally_outstanding_bills')
                    ->whereColumn('tally_outstanding_bills.bill_name', 'tally_vouchers.voucher_number')
                    ->where('tally_outstanding_bills.tally_company_id', $companyId)
                    ->where('tally_outstanding_bills.pending_amount', '!=', 0);
            });
        } elseif ($statusFilter === 'overdue') {
            $queryBuilder->whereExists(static function ($sub) use ($companyId, $today): void {
                $sub->select(DB::raw('1'))
                    ->from('tally_outstanding_bills')
                    ->whereColumn('tally_outstanding_bills.bill_name', 'tally_vouchers.voucher_number')
                    ->where('tally_outstanding_bills.tally_company_id', $companyId)
                    ->where('tally_outstanding_bills.pending_amount', '!=', 0)
                    ->whereNotNull('tally_outstanding_bills.due_date')
                    ->where('tally_outstanding_bills.due_date', '<', $today);
            });
        } elseif ($statusFilter === 'paid') {
            $queryBuilder->where('tally_vouchers.is_cancelled', false)
                ->where('tally_vouchers.is_optional', false)
                ->whereNotExists(static function ($sub) use ($companyId): void {
                    $sub->select(DB::raw('1'))
                        ->from('tally_outstanding_bills')
                        ->whereColumn('tally_outstanding_bills.bill_name', 'tally_vouchers.voucher_number')
                        ->where('tally_outstanding_bills.tally_company_id', $companyId)
                        ->where('tally_outstanding_bills.pending_amount', '!=', 0);
                });
        } elseif ($statusFilter === 'pending_sync') {
            $queryBuilder->whereExists(static function ($sub) use ($companyId): void {
                $sub->select(DB::raw('1'))
                    ->from('tally_outbox_jobs')
                    ->whereColumn('tally_outbox_jobs.remote_id', 'tally_vouchers.remote_id')
                    ->where('tally_outbox_jobs.tally_company_id', $companyId)
                    ->whereIn('tally_outbox_jobs.status', ['awaiting_approval', 'pending', 'leased', 'verifying']);
            });
        }

        $voucherTypeParent = trim((string) request()->input('voucher_type_parent', ''));

        if ($voucherTypeParent !== '') {
            $queryBuilder->where('tally_vouchers.voucher_type_parent', $voucherTypeParent);
        }

        $this->addFilter('voucher_date', 'tally_vouchers.voucher_date');
        $this->addFilter('voucher_number', 'tally_vouchers.voucher_number');
        $this->addFilter('voucher_type_parent', 'tally_vouchers.voucher_type_parent');
        $this->addFilter('party_name', 'tally_vouchers.party_name');

        if ($canViewPurchaseCost) {
            $this->addFilter('total_amount', 'tally_vouchers.total_amount');
        }

        return $queryBuilder;
    }

    /**
     * Register localized columns for the voucher register DataGrid.
     */
    public function prepareColumns(): void
    {
        $canViewPurchaseCost = CheckCompanyPermission::canViewPurchaseCost($this->resolveCompanyAccess());

        $this->addColumn([
            'index' => 'voucher_date',
            'label' => tally_t('tally_sync::app.vouchers.col-date'),
            'type' => 'date',
            'sortable' => true,
            'filterable' => true,
            'filterable_type' => 'date_range',
        ]);

        $this->addColumn([
            'index' => 'voucher_number',
            'label' => tally_t('tally_sync::app.vouchers.col-number'),
            'type' => 'string',
            'searchable' => true,
            'sortable' => true,
            'filterable' => true,
            'closure' => static function ($row): string {
                return '<span class="font-mono font-semibold">'.e((string) ($row->voucher_number ?: '#'.$row->id)).'</span>';
            },
        ]);

        $this->addColumn([
            'index' => 'voucher_type_parent',
            'label' => tally_t('tally_sync::app.vouchers.col-type'),
            'type' => 'string',
            'sortable' => true,
            'filterable' => true,
            'closure' => static function ($row): string {
                return '<span class="inline-flex rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-700 dark:bg-gray-800 dark:text-gray-200">'
                    .e((string) $row->voucher_type)
                    .'</span>';
            },
        ]);

        $this->addColumn([
            'index' => 'party_name',
            'label' => tally_t('tally_sync::app.vouchers.col-party'),
            'type' => 'string',
            'searchable' => true,
            'sortable' => true,
            'filterable' => true,
            'closure' => static function ($row): string {
                $gstin = $row->party_gstin ? '<div class="font-mono text-[11px] text-gray-500">'.e((string) $row->party_gstin).'</div>' : '';

                return '<div class="font-semibold text-gray-800 dark:text-white">'.e((string) ($row->party_name ?: '—')).'</div>'.$gstin;
            },
        ]);

        $this->addColumn([
            'index' => 'total_amount',
            'label' => tally_t('tally_sync::app.vouchers.col-amount'),
            'type' => 'decimal',
            'sortable' => $canViewPurchaseCost,
            'filterable' => $canViewPurchaseCost,
            'closure' => static function ($row): string {
                if ($row->total_amount === null) {
                    return '<span class="text-xs text-gray-400">Restricted</span>';
                }

                return '<span class="font-mono font-bold">'.e(PaiseFormatter::formatInrDecimal((string) $row->total_amount)).'</span>';
            },
        ]);

        $this->addColumn([
            'index' => 'is_optional',
            'label' => tally_t('tally_sync::app.vouchers.col-status'),
            'type' => 'boolean',
            'sortable' => true,
            'closure' => static function ($row): string {
                if ((bool) $row->is_cancelled) {
                    return '<span class="label-canceled">'.e(tally_t('tally_sync::app.vouchers.filter-cancelled')).'</span>';
                }

                if ((bool) $row->is_optional) {
                    return '<span class="label-pending">'.e(tally_t('tally_sync::app.vouchers.filter-optional')).'</span>';
                }

                return '<span class="label-active">'.e(tally_t('tally_sync::app.vouchers.statuses.confirmed')).'</span>';
            },
        ]);

        $this->addColumn([
            'index' => 'share_count',
            'label' => tally_t('tally_sync::app.vouchers.col-shared'),
            'type' => 'integer',
            'sortable' => true,
            'closure' => static function ($row): string {
                if ((int) $row->share_count > 0) {
                    return '<span class="label-active">'.e(tally_t('tally_sync::app.vouchers.shared-badge', ['count' => (int) $row->share_count])).'</span>';
                }

                return '<span class="text-xs text-gray-500">'.e(tally_t('tally_sync::app.vouchers.not-shared-badge')).'</span>';
            },
        ]);
    }

    /**
     * Register view and download actions for each voucher row.
     */
    public function prepareActions(): void
    {
        if (bouncer()->hasPermission('tally_sync.vouchers')) {
            $this->addAction([
                'icon' => 'icon-view',
                'title' => tally_t('tally_sync::app.common.view'),
                'method' => 'GET',
                'url' => static fn ($row): string => route('admin.tally_sync.vouchers.view', $row->id),
            ]);

            $this->addAction([
                'icon' => 'icon-export',
                'title' => tally_t('tally_sync::app.vouchers.download-pdf'),
                'method' => 'GET',
                'url' => static fn ($row): string => route('admin.tally_sync.vouchers.pdf', $row->id),
            ]);
        }
    }
}
