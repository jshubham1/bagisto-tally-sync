<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallyOutboxJob as TallyOutboxJobContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;
use Webkul\User\Models\AdminProxy;

class TallyOutboxJob extends Model implements TallyOutboxJobContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_outbox_jobs';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'tally_company_id',
        'idempotency_key',
        'remote_id',
        'entity_type',
        'posting_mode',
        'voucher_date',
        'source_type',
        'source_id',
        'payload_json',
        'status',
        'attempts',
        'max_attempts',
        'lease_token',
        'leased_by_agent_id',
        'leased_until',
        'tally_guid',
        'tally_master_id',
        'tally_voucher_number',
        'error_code',
        'error_message',
        'rejection_reason',
        'created_by_admin_id',
        'approved_by_admin_id',
        'rejected_by_admin_id',
        'approved_at',
        'confirmed_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'voucher_date' => 'date:Y-m-d',
        'source_id' => 'integer',
        'payload_json' => 'array',
        'attempts' => 'integer',
        'max_attempts' => 'integer',
        'leased_until' => 'datetime',
        'tally_master_id' => 'integer',
        'approved_at' => 'datetime',
        'confirmed_at' => 'datetime',
    ];

    /**
     * Company targeted by this outbox job.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Agent currently holding the lease for this outbox job.
     */
    public function leasedByAgent(): BelongsTo
    {
        return $this->belongsTo(TallyAgentProxy::modelClass(), 'leased_by_agent_id');
    }

    /**
     * Admin who created this outbox job.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(AdminProxy::modelClass(), 'created_by_admin_id');
    }

    /**
     * Admin who approved this outbox job.
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(AdminProxy::modelClass(), 'approved_by_admin_id');
    }

    /**
     * Admin who rejected this outbox job.
     */
    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(AdminProxy::modelClass(), 'rejected_by_admin_id');
    }
}
