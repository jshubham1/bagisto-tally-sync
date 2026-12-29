<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallyOutstandingBill as TallyOutstandingBillContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;

class TallyOutstandingBill extends Model implements TallyOutstandingBillContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_outstanding_bills';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'tally_company_id',
        'bill_key_hash',
        'ledger_guid',
        'party_name',
        'party_group',
        'bill_name',
        'bill_date',
        'due_date',
        'credit_days',
        'bill_type',
        'opening_amount',
        'pending_amount',
        'is_debit',
        'is_advance',
        'snapshot_batch_id',
        'synced_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'bill_date' => 'date:Y-m-d',
        'due_date' => 'date:Y-m-d',
        'credit_days' => 'integer',
        'opening_amount' => 'decimal:2',
        'pending_amount' => 'decimal:2',
        'is_debit' => 'boolean',
        'is_advance' => 'boolean',
        'synced_at' => 'datetime',
    ];

    /**
     * Company owning this outstanding bill.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }
}
