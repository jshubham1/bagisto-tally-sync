<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallyReminderRule as TallyReminderRuleContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;
use Webkul\User\Models\AdminProxy;

class TallyReminderRule extends Model implements TallyReminderRuleContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_reminder_rules';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'tally_company_id',
        'name',
        'scope_type',
        'scope_value',
        'channel',
        'cadence',
        'offset_days',
        'send_time_ist',
        'min_overdue_amount',
        'template_locale',
        'auto_stop_on_paid',
        'is_enabled',
        'last_run_at',
        'created_by_admin_id',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'offset_days' => 'integer',
        'min_overdue_amount' => 'decimal:2',
        'auto_stop_on_paid' => 'boolean',
        'is_enabled' => 'boolean',
        'last_run_at' => 'datetime',
    ];

    /**
     * Company owning this reminder rule.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Admin who created this reminder rule.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(AdminProxy::modelClass(), 'created_by_admin_id');
    }
}
