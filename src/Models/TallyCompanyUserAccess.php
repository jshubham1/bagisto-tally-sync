<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallyCompanyUserAccess as TallyCompanyUserAccessContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;
use Webkul\User\Models\AdminProxy;

class TallyCompanyUserAccess extends Model implements TallyCompanyUserAccessContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_company_user_access';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'tally_company_id',
        'admin_id',
        'role_preset',
        'can_view_pnl',
        'can_view_balance_sheet',
        'can_view_trial_balance',
        'can_view_purchase_cost',
        'can_view_cash_bank',
        'can_manage_backups',
        'can_approve_vouchers',
        'voucher_permissions_json',
        'allowed_ledger_groups_json',
        'allowed_stock_groups_json',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'admin_id' => 'integer',
        'can_view_pnl' => 'boolean',
        'can_view_balance_sheet' => 'boolean',
        'can_view_trial_balance' => 'boolean',
        'can_view_purchase_cost' => 'boolean',
        'can_view_cash_bank' => 'boolean',
        'can_manage_backups' => 'boolean',
        'can_approve_vouchers' => 'boolean',
        'voucher_permissions_json' => 'array',
        'allowed_ledger_groups_json' => 'array',
        'allowed_stock_groups_json' => 'array',
    ];

    /**
     * Company governed by this access row.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Admin user granted this access row.
     */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(AdminProxy::modelClass(), 'admin_id');
    }
}
