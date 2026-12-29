<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallySyncRun as TallySyncRunContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;

class TallySyncRun extends Model implements TallySyncRunContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_sync_runs';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'tally_company_id',
        'tally_agent_id',
        'idempotency_key',
        'payload_hash',
        'sync_batch_id',
        'chunk_index',
        'total_chunks',
        'run_type',
        'status',
        'rows_received',
        'rows_upserted',
        'rows_deleted',
        'alter_id_from',
        'alter_id_to',
        'duration_ms',
        'error_summary',
        'started_at',
        'finished_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'chunk_index' => 'integer',
        'total_chunks' => 'integer',
        'rows_received' => 'integer',
        'rows_upserted' => 'integer',
        'rows_deleted' => 'integer',
        'alter_id_from' => 'integer',
        'alter_id_to' => 'integer',
        'duration_ms' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /**
     * Company associated with this sync run.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Agent that executed this sync run.
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(TallyAgentProxy::modelClass(), 'tally_agent_id');
    }
}
