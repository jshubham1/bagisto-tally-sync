<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallyLedger as TallyLedgerContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;
use Webkul\Customer\Models\CustomerProxy;

class TallyLedger extends Model implements TallyLedgerContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_ledgers';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'tally_company_id',
        'tally_guid',
        'master_id',
        'alter_id',
        'name',
        'parent_group',
        'primary_group',
        'gstin',
        'gst_reg_type',
        'pan',
        'mobile',
        'phone',
        'email',
        'state_name',
        'pincode',
        'address_text',
        'is_billwise_on',
        'is_favourite',
        'credit_days',
        'credit_limit',
        'opening_balance',
        'closing_balance',
        'linked_customer_id',
        'linked_external_type',
        'linked_external_id',
        'deleted_in_tally_at',
        'synced_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'master_id' => 'integer',
        'alter_id' => 'integer',
        'is_billwise_on' => 'boolean',
        'is_favourite' => 'boolean',
        'credit_days' => 'integer',
        'credit_limit' => 'decimal:2',
        'opening_balance' => 'decimal:2',
        'closing_balance' => 'decimal:2',
        'linked_customer_id' => 'integer',
        'linked_external_id' => 'integer',
        'deleted_in_tally_at' => 'datetime',
        'synced_at' => 'datetime',
    ];

    /**
     * Company owning this ledger.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Linked Bagisto customer record, if mapped.
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(CustomerProxy::modelClass(), 'linked_customer_id');
    }
}
