<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallyGodown as TallyGodownContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;
use Webkul\Inventory\Models\InventorySourceProxy;

class TallyGodown extends Model implements TallyGodownContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_godowns';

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
        'inventory_source_id',
        'sync_to_bagisto',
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
        'inventory_source_id' => 'integer',
        'sync_to_bagisto' => 'boolean',
        'deleted_in_tally_at' => 'datetime',
    ];

    /**
     * Company owning this godown.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Mapped Bagisto inventory source, if configured.
     */
    public function inventorySource(): BelongsTo
    {
        return $this->belongsTo(InventorySourceProxy::modelClass(), 'inventory_source_id');
    }
}
