<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallyCommunicationLog as TallyCommunicationLogContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;
use Webkul\User\Models\AdminProxy;

class TallyCommunicationLog extends Model implements TallyCommunicationLogContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_communication_logs';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'tally_company_id',
        'dedupe_key',
        'channel',
        'message_type',
        'ledger_guid',
        'reference_type',
        'reference_id',
        'recipient_masked',
        'locale',
        'status',
        'provider_ref',
        'error_code',
        'sent_by_admin_id',
        'sent_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'reference_id' => 'integer',
        'sent_at' => 'datetime',
    ];

    /**
     * Company associated with this communication log.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Admin who initiated this communication, if manual.
     */
    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(AdminProxy::modelClass(), 'sent_by_admin_id');
    }
}
