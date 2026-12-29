<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use OpenTally\BagistoTallySync\Contracts\TallyAgent as TallyAgentContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;
use Webkul\User\Models\AdminProxy;

class TallyAgent extends Model implements TallyAgentContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_agents';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'machine_name',
        'os_version',
        'agent_version',
        'tally_app_name',
        'tally_version',
        'tally_edition',
        'is_educational_mode',
        'token_hash',
        'hmac_secret_encrypted',
        'previous_token_hash',
        'previous_hmac_secret_encrypted',
        'previous_credentials_expires_at',
        'rotation_requested_at',
        'status',
        'diagnostics_json',
        'last_heartbeat_at',
        'last_ip',
        'force_sync_requested_at',
        'created_by_admin_id',
        'revoked_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'token_hash',
        'hmac_secret_encrypted',
        'previous_token_hash',
        'previous_hmac_secret_encrypted',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'is_educational_mode' => 'boolean',
        'previous_credentials_expires_at' => 'datetime',
        'rotation_requested_at' => 'datetime',
        'diagnostics_json' => 'array',
        'last_heartbeat_at' => 'datetime',
        'force_sync_requested_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    /**
     * Admin who created the pairing code for this agent.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(AdminProxy::modelClass(), 'created_by_admin_id');
    }

    /**
     * Companies currently linked to this connector agent.
     */
    public function companies(): HasMany
    {
        return $this->hasMany(TallyCompanyProxy::modelClass(), 'tally_agent_id');
    }
}
