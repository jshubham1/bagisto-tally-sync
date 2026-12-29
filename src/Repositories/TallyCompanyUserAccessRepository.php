<?php

namespace OpenTally\BagistoTallySync\Repositories;

use OpenTally\BagistoTallySync\Contracts\TallyCompanyUserAccess as TallyCompanyUserAccessContract;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use Webkul\Core\Eloquent\Repository;

class TallyCompanyUserAccessRepository extends Repository
{
    /**
     * Specify the Concord contract class name.
     */
    public function model(): string
    {
        return TallyCompanyUserAccessContract::class;
    }

    /**
     * Find the company access record for a given company and admin user.
     */
    public function findForCompanyAndAdmin(int $companyId, int $adminId): ?TallyCompanyUserAccess
    {
        return $this->model
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->where('admin_id', $adminId)
            ->first();
    }

    /**
     * Ensure an admin user has owner-level access to a synced company.
     */
    public function seedOwnerAccess(int $companyId, int $adminId): void
    {
        $now = now();

        $this->model->newQuery()->insertOrIgnore([
            'tally_company_id' => $companyId,
            'admin_id' => $adminId,
            'role_preset' => 'owner',
            'can_view_pnl' => true,
            'can_view_balance_sheet' => true,
            'can_view_trial_balance' => true,
            'can_view_purchase_cost' => true,
            'can_view_cash_bank' => true,
            'can_manage_backups' => true,
            'can_approve_vouchers' => true,
            'voucher_permissions_json' => json_encode([
                '*' => [
                    'read' => true,
                    'create' => true,
                    'edit' => true,
                    'cancel' => true,
                    'approve' => true,
                ],
            ]),
            'allowed_ledger_groups_json' => null,
            'allowed_stock_groups_json' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
