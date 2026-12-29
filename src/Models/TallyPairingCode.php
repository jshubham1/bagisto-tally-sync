<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallyPairingCode as TallyPairingCodeContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;
use Webkul\User\Models\AdminProxy;

class TallyPairingCode extends Model implements TallyPairingCodeContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_pairing_codes';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'code_hash',
        'agent_label',
        'created_by_admin_id',
        'expires_at',
        'consumed_at',
        'revoked_at',
        'consumed_by_agent_id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'code_hash',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    /**
     * Admin who generated this pairing code.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(AdminProxy::modelClass(), 'created_by_admin_id');
    }

    /**
     * Agent that redeemed this pairing code.
     */
    public function consumedByAgent(): BelongsTo
    {
        return $this->belongsTo(TallyAgentProxy::modelClass(), 'consumed_by_agent_id');
    }
}
