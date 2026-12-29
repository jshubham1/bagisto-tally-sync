<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallyReportSnapshot as TallyReportSnapshotContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;

class TallyReportSnapshot extends Model implements TallyReportSnapshotContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_report_snapshots';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'tally_company_id',
        'report_key_hash',
        'report_type',
        'period_from',
        'period_to',
        'alt_mst_id',
        'alt_vch_id',
        'payload_json',
        'is_balanced',
        'checksum_sha256',
        'fetched_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'period_from' => 'date:Y-m-d',
        'period_to' => 'date:Y-m-d',
        'alt_mst_id' => 'integer',
        'alt_vch_id' => 'integer',
        'is_balanced' => 'boolean',
        'fetched_at' => 'datetime',
    ];

    /**
     * Company owning this financial or inventory report snapshot.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }
}
