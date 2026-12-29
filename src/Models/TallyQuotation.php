<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallyQuotation as TallyQuotationContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;
use Webkul\User\Models\AdminProxy;

class TallyQuotation extends Model implements TallyQuotationContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_quotations';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'tally_company_id',
        'quote_number',
        'quote_date',
        'valid_until',
        'party_ledger_guid',
        'party_name',
        'party_mobile',
        'party_gstin',
        'status',
        'taxable_amount',
        'tax_amount',
        'total_amount',
        'items_json',
        'terms_text',
        'converted_outbox_job_id',
        'shared_at',
        'created_by_admin_id',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'quote_date' => 'date:Y-m-d',
        'valid_until' => 'date:Y-m-d',
        'taxable_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'items_json' => 'array',
        'shared_at' => 'datetime',
    ];

    /**
     * Company owning this quotation.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Outbox job created when converting this quotation.
     */
    public function convertedOutboxJob(): BelongsTo
    {
        return $this->belongsTo(TallyOutboxJobProxy::modelClass(), 'converted_outbox_job_id');
    }

    /**
     * Admin who created this quotation.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(AdminProxy::modelClass(), 'created_by_admin_id');
    }
}
