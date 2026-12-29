<?php

namespace OpenTally\BagistoTallySync\DataGrids;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;

class QuotationDataGrid extends BaseTallyDataGrid
{
    /**
     * Default sort column for quotation listings.
     *
     * @var ?string
     */
    protected $sortColumn = 'tally_quotations.id';

    /**
     * Prepare the multi-DB query builder for non-accounting quotations.
     */
    public function prepareQueryBuilder(): Builder
    {
        $queryBuilder = DB::table('tally_quotations')
            ->select([
                'tally_quotations.id',
                'tally_quotations.quote_number',
                'tally_quotations.quote_date',
                'tally_quotations.valid_until',
                'tally_quotations.party_name',
                'tally_quotations.party_mobile',
                'tally_quotations.status',
                'tally_quotations.total_amount',
                'tally_quotations.converted_outbox_job_id',
            ])
            ->where('tally_quotations.tally_company_id', $this->resolveCompanyId());

        $this->addFilter('quote_number', 'tally_quotations.quote_number');
        $this->addFilter('party_name', 'tally_quotations.party_name');
        $this->addFilter('status', 'tally_quotations.status');
        $this->addFilter('quote_date', 'tally_quotations.quote_date');

        return $queryBuilder;
    }

    /**
     * Register localized columns for the quotations DataGrid.
     */
    public function prepareColumns(): void
    {
        $this->addColumn([
            'index' => 'quote_number',
            'label' => tally_t('tally_sync::app.vouchers.col-number'),
            'type' => 'string',
            'searchable' => true,
            'sortable' => true,
            'filterable' => true,
        ]);

        $this->addColumn([
            'index' => 'quote_date',
            'label' => tally_t('tally_sync::app.common.date'),
            'type' => 'date',
            'sortable' => true,
            'filterable' => true,
            'filterable_type' => 'date_range',
        ]);

        $this->addColumn([
            'index' => 'party_name',
            'label' => tally_t('tally_sync::app.vouchers.col-party'),
            'type' => 'string',
            'searchable' => true,
            'sortable' => true,
            'filterable' => true,
        ]);

        $this->addColumn([
            'index' => 'total_amount',
            'label' => tally_t('tally_sync::app.vouchers.col-amount'),
            'type' => 'decimal',
            'sortable' => true,
            'closure' => static fn ($row): string => '<span class="font-mono font-bold">'.e(PaiseFormatter::formatInrDecimal((string) $row->total_amount)).'</span>',
        ]);

        $this->addColumn([
            'index' => 'status',
            'label' => tally_t('tally_sync::app.common.status'),
            'type' => 'string',
            'sortable' => true,
            'filterable' => true,
            'closure' => static function ($row): string {
                $badge = match ((string) $row->status) {
                    'converted_so', 'converted_inv' => 'label-active',
                    'cancelled', 'expired' => 'label-canceled',
                    default => 'label-pending',
                };

                return '<span class="'.$badge.'">'.e(strtoupper(str_replace('_', ' ', (string) $row->status))).'</span>';
            },
        ]);
    }
}
