<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallyVoucherLedgerEntry as TallyVoucherLedgerEntryContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;

class TallyVoucherLedgerEntry extends Model implements TallyVoucherLedgerEntryContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_voucher_ledger_entries';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'tally_company_id',
        'tally_voucher_id',
        'entry_index',
        'ledger_guid',
        'ledger_name',
        'is_party_ledger',
        'is_debit',
        'signed_amount',
        'bill_allocations_json',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'entry_index' => 'integer',
        'is_party_ledger' => 'boolean',
        'is_debit' => 'boolean',
        'signed_amount' => 'decimal:2',
        'bill_allocations_json' => 'array',
    ];

    /**
     * Parent voucher for this ledger entry.
     */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(TallyVoucherProxy::modelClass(), 'tally_voucher_id');
    }

    /**
     * Company owning this ledger entry.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }
}
