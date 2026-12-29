<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use OpenTally\BagistoTallySync\Contracts\TallyStockItem as TallyStockItemContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;

class TallyStockItem extends Model implements TallyStockItemContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_stock_items';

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
        'part_no',
        'stock_group_name',
        'stock_group_guid',
        'category_name',
        'base_unit',
        'additional_unit',
        'unit_conversion',
        'reorder_level',
        'min_order_qty',
        'has_batches',
        'hsn_code',
        'gst_rate',
        'gst_taxability',
        'opening_qty',
        'closing_qty',
        'closing_rate',
        'closing_qty_display',
        'closing_value',
        'standard_cost',
        'standard_price',
        'aliases_json',
        'godown_balances_json',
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
        'unit_conversion' => 'decimal:4',
        'reorder_level' => 'decimal:4',
        'min_order_qty' => 'decimal:4',
        'has_batches' => 'boolean',
        'gst_rate' => 'decimal:2',
        'opening_qty' => 'decimal:4',
        'closing_qty' => 'decimal:4',
        'closing_rate' => 'decimal:4',
        'closing_value' => 'decimal:2',
        'standard_cost' => 'decimal:4',
        'standard_price' => 'decimal:4',
        'aliases_json' => 'array',
        'godown_balances_json' => 'array',
        'deleted_in_tally_at' => 'datetime',
        'synced_at' => 'datetime',
    ];

    /**
     * Company owning this stock item.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Opt-in Bagisto SKU mapping for this stock item.
     */
    public function skuMapping(): HasOne
    {
        return $this->hasOne(TallySkuMappingProxy::modelClass(), 'tally_stock_item_id');
    }
}
