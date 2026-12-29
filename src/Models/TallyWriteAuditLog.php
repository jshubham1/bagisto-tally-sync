<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallyWriteAuditLog as TallyWriteAuditLogContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;
use Webkul\User\Models\AdminProxy;

class TallyWriteAuditLog extends Model implements TallyWriteAuditLogContract
{
    use NormalizesEmptyStrings;

    /**
     * Disable updated_at column for immutable append-only audit logs.
     *
     * @var null
     */
    public const UPDATED_AT = null;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_write_audit_logs';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'tally_company_id',
        'tally_outbox_job_id',
        'tally_agent_id',
        'admin_id',
        'action_type',
        'posting_mode',
        'remote_id',
        'tally_guid',
        'request_sha256',
        'request_xml_encrypted',
        'response_xml_encrypted',
        'counters_json',
        'readback_verdict',
        'error_code',
        'error_message',
        'duration_ms',
        'client_ip',
        'created_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'request_xml_encrypted',
        'response_xml_encrypted',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'counters_json' => 'array',
        'duration_ms' => 'integer',
        'created_at' => 'datetime',
    ];

    /**
     * Company associated with this write audit log.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Outbox job associated with this write attempt.
     */
    public function outboxJob(): BelongsTo
    {
        return $this->belongsTo(TallyOutboxJobProxy::modelClass(), 'tally_outbox_job_id');
    }

    /**
     * Agent that executed this write attempt.
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(TallyAgentProxy::modelClass(), 'tally_agent_id');
    }

    /**
     * Admin who initiated or approved this write attempt.
     */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(AdminProxy::modelClass(), 'admin_id');
    }
}
