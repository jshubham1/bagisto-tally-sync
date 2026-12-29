<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallyVoucherLine as TallyVoucherLineContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;

class TallyVoucherLine extends Model implements TallyVoucherLineContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_voucher_lines';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'tally_company_id',
        'tally_voucher_id',
        'line_index',
        'stock_item_guid',
        'stock_item_name',
        'sku_part_no',
        'godown_name',
        'batch_name',
        'unit',
        'hsn_code',
        'accounting_ledger_name',
        'actual_qty',
        'billed_qty',
        'rate',
        'discount_pct',
        'gst_rate',
        'amount',
        'is_debit',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'line_index' => 'integer',
        'actual_qty' => 'decimal:4',
        'billed_qty' => 'decimal:4',
        'rate' => 'decimal:4',
        'discount_pct' => 'decimal:2',
        'gst_rate' => 'decimal:2',
        'amount' => 'decimal:2',
        'is_debit' => 'boolean',
    ];

    /**
     * Parent voucher for this inventory line.
     */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(TallyVoucherProxy::modelClass(), 'tally_voucher_id');
    }

    /**
     * Company owning this voucher line.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }
}
