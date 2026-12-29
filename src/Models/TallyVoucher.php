<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use OpenTally\BagistoTallySync\Contracts\TallyVoucher as TallyVoucherContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;

class TallyVoucher extends Model implements TallyVoucherContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_vouchers';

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
        'remote_id',
        'voucher_type',
        'voucher_type_parent',
        'voucher_number',
        'voucher_date',
        'effective_date',
        'reference_date',
        'reference_no',
        'party_ledger_guid',
        'party_name',
        'party_gstin',
        'place_of_supply',
        'cost_centre_name',
        'total_amount',
        'taxable_amount',
        'tax_amount',
        'narration',
        'is_invoice',
        'is_cancelled',
        'is_optional',
        'is_post_dated',
        'shared_at',
        'share_count',
        'deleted_in_tally_at',
        'synced_at',
        'source_type',
        'source_id',
        'payload_hash',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'master_id' => 'integer',
        'alter_id' => 'integer',
        'voucher_date' => 'date:Y-m-d',
        'effective_date' => 'date:Y-m-d',
        'reference_date' => 'date:Y-m-d',
        'total_amount' => 'decimal:2',
        'taxable_amount' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'is_invoice' => 'boolean',
        'is_cancelled' => 'boolean',
        'is_optional' => 'boolean',
        'is_post_dated' => 'boolean',
        'shared_at' => 'datetime',
        'share_count' => 'integer',
        'deleted_in_tally_at' => 'datetime',
        'synced_at' => 'datetime',
        'source_id' => 'integer',
    ];

    /**
     * Company owning this voucher.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Inventory lines belonging to this voucher.
     */
    public function lines(): HasMany
    {
        return $this->hasMany(TallyVoucherLineProxy::modelClass(), 'tally_voucher_id');
    }

    /**
     * Accounting ledger entries belonging to this voucher.
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(TallyVoucherLedgerEntryProxy::modelClass(), 'tally_voucher_id');
    }
}
