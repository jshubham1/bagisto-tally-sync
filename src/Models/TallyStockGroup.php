<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallyStockGroup as TallyStockGroupContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;

class TallyStockGroup extends Model implements TallyStockGroupContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_stock_groups';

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
        'parent_name',
        'parent_guid',
        'hsn_code',
        'gst_rate',
        'deleted_in_tally_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'master_id' => 'integer',
        'alter_id' => 'integer',
        'gst_rate' => 'decimal:2',
        'deleted_in_tally_at' => 'datetime',
    ];

    /**
     * Company owning this stock group.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }
}
