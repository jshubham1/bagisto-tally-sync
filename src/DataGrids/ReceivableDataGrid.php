<?php

namespace OpenTally\BagistoTallySync\DataGrids;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Http\Middleware\CheckCompanyPermission;
use OpenTally\BagistoTallySync\Support\SignPresenter;

class ReceivableDataGrid extends BaseTallyDataGrid
{
    /**
     * Default sort column for outstanding bill listings.
     *
     * @var ?string
     */
    protected $sortColumn = 'tally_outstanding_bills.due_date';

    /**
     * Default sort order showing oldest overdue bills first.
     *
     * @var string
     */
    protected $sortOrder = 'asc';

    /**
     * Prepare the multi-DB query builder for receivable or payable bills with RBAC scoping.
     */
    public function prepareQueryBuilder(): Builder
    {
        $companyId = $this->resolveCompanyId();

        $tablePrefix = DB::getTablePrefix();

        $allowedGroups = CheckCompanyPermission::allowedLedgerGroups($this->resolveCompanyAccess());

        $billType = request()->input('bill_type') === 'payable' ? 'payable' : 'receivable';

        $queryBuilder = DB::table('tally_outstanding_bills')
            ->select([
                'tally_outstanding_bills.id',
                'tally_outstanding_bills.ledger_guid',
                'tally_outstanding_bills.party_name',
                'tally_outstanding_bills.party_group',
                'tally_outstanding_bills.bill_name',
                'tally_outstanding_bills.bill_date',
                'tally_outstanding_bills.due_date',
                'tally_outstanding_bills.pending_amount',
                'tally_outstanding_bills.bill_type',
            ])
            ->where('tally_outstanding_bills.tally_company_id', $companyId)
            ->where('tally_outstanding_bills.bill_type', $billType);

        if (
            $allowedGroups !== null
            && $allowedGroups !== []
        ) {
            $lower = array_values(array_unique(array_map(static fn (string $g): string => strtolower($g), $allowedGroups)));

            $placeholders = implode(', ', array_fill(0, count($lower), '?'));

            $queryBuilder->where(static function ($query) use ($companyId, $tablePrefix, $placeholders, $lower): void {
                $query->whereRaw("LOWER(COALESCE({$tablePrefix}tally_outstanding_bills.party_group, '')) IN ({$placeholders})", $lower)
                    ->orWhereExists(static function ($sub) use ($companyId, $tablePrefix, $placeholders, $lower): void {
                        $sub->select(DB::raw('1'))
                            ->from('tally_ledgers')
                            ->where('tally_ledgers.tally_company_id', $companyId)
                            ->whereColumn('tally_ledgers.tally_guid', 'tally_outstanding_bills.ledger_guid')
                            ->where(static function ($inner) use ($tablePrefix, $placeholders, $lower): void {
                                $inner->whereRaw("LOWER(COALESCE({$tablePrefix}tally_ledgers.parent_group, '')) IN ({$placeholders})", $lower)
                                    ->orWhereRaw("LOWER(COALESCE({$tablePrefix}tally_ledgers.primary_group, '')) IN ({$placeholders})", $lower);
                            });
                    });
            });
        }

        $this->addFilter('party_name', 'tally_outstanding_bills.party_name');
        $this->addFilter('bill_name', 'tally_outstanding_bills.bill_name');
        $this->addFilter('due_date', 'tally_outstanding_bills.due_date');
        $this->addFilter('pending_amount', 'tally_outstanding_bills.pending_amount');

        return $queryBuilder;
    }

    /**
     * Register localized columns for the outstanding receivables/payables DataGrid.
     */
    public function prepareColumns(): void
    {
        $this->addColumn([
            'index' => 'party_name',
            'label' => tally_t('tally_sync::app.parties.col-name'),
            'type' => 'string',
            'searchable' => true,
            'sortable' => true,
            'filterable' => true,
        ]);

        $this->addColumn([
            'index' => 'bill_name',
            'label' => tally_t('tally_sync::app.parties.col-bill-no'),
            'type' => 'string',
            'searchable' => true,
            'sortable' => true,
            'filterable' => true,
        ]);

        $this->addColumn([
            'index' => 'bill_date',
            'label' => tally_t('tally_sync::app.common.date'),
            'type' => 'date',
            'sortable' => true,
        ]);

        $this->addColumn([
            'index' => 'due_date',
            'label' => tally_t('tally_sync::app.parties.col-due-date'),
            'type' => 'date',
            'sortable' => true,
            'filterable' => true,
            'filterable_type' => 'date_range',
            'closure' => static function ($row): string {
                $ref = $row->due_date ?? $row->bill_date;

                if (! $ref) {
                    return '—';
                }

                $due = Carbon::parse((string) $ref)->startOfDay();

                $today = Carbon::now('Asia/Kolkata')->startOfDay();

                if ($due->gt($today)) {
                    return e((string) $ref).' <span class="label-active">'.e(tally_t('tally_sync::app.parties.ageing-not-due')).'</span>';
                }

                $days = (int) $due->diffInDays($today);

                return e((string) $ref).' <span class="label-canceled">'.$days.'d '.e(tally_t('tally_sync::app.parties.ageing-overdue')).'</span>';
            },
        ]);

        $this->addColumn([
            'index' => 'pending_amount',
            'label' => tally_t('tally_sync::app.parties.col-pending'),
            'type' => 'decimal',
            'sortable' => true,
            'closure' => static fn ($row): string => '<span class="font-mono font-bold">'.e(SignPresenter::presentFromDecimal((string) $row->pending_amount)).'</span>',
        ]);
    }
}
