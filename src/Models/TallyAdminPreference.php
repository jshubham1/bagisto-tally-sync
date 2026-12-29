<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallyAdminPreference as TallyAdminPreferenceContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;
use Webkul\User\Models\AdminProxy;

class TallyAdminPreference extends Model implements TallyAdminPreferenceContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_admin_preferences';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'admin_id',
        'ui_locale',
        'whatsapp_template_locale',
        'default_company_id',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'admin_id' => 'integer',
        'default_company_id' => 'integer',
    ];

    /**
     * Admin user owning these preferences.
     */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(AdminProxy::modelClass(), 'admin_id');
    }

    /**
     * Default active Tally company for this admin user.
     */
    public function defaultCompany(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'default_company_id');
    }
}
