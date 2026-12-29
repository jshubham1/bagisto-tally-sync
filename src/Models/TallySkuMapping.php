<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallySkuMapping as TallySkuMappingContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;
use Webkul\Product\Models\ProductProxy;
use Webkul\User\Models\AdminProxy;

class TallySkuMapping extends Model implements TallySkuMappingContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_sku_mappings';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'tally_company_id',
        'tally_stock_item_id',
        'product_id',
        'bagisto_sku',
        'match_method',
        'qty_multiplier',
        'sync_stock_enabled',
        'sync_hsn_gst_enabled',
        'sync_price_enabled',
        'last_pushed_qty',
        'last_pushed_at',
        'mapped_by_admin_id',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'product_id' => 'integer',
        'qty_multiplier' => 'decimal:4',
        'sync_stock_enabled' => 'boolean',
        'sync_hsn_gst_enabled' => 'boolean',
        'sync_price_enabled' => 'boolean',
        'last_pushed_qty' => 'integer',
        'last_pushed_at' => 'datetime',
    ];

    /**
     * Company owning this SKU mapping.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Mirrored Tally stock item linked by this mapping.
     */
    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(TallyStockItemProxy::modelClass(), 'tally_stock_item_id');
    }

    /**
     * Linked Bagisto leaf product.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(ProductProxy::modelClass(), 'product_id');
    }

    /**
     * Admin who configured this mapping.
     */
    public function mappedBy(): BelongsTo
    {
        return $this->belongsTo(AdminProxy::modelClass(), 'mapped_by_admin_id');
    }
}
