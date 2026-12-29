<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\Http\Requests\UpdateTeamAccessRequest;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyLedgerRepository;
use OpenTally\BagistoTallySync\Repositories\TallyStockGroupRepository;
use OpenTally\BagistoTallySync\Services\OutboxWriteService;
use Webkul\User\Repositories\AdminRepository;

class TeamAccessController extends TallyAdminController
{
    /**
     * Preset capability profiles matching Owner, Accountant, Sales Staff, and Viewer roles.
     *
     * @var array<string, array<string, mixed>>
     */
    protected const ROLE_PRESETS = [
        'owner' => [
            'can_view_pnl' => true,
            'can_view_balance_sheet' => true,
            'can_view_trial_balance' => true,
            'can_view_purchase_cost' => true,
            'can_view_cash_bank' => true,
            'can_manage_backups' => true,
            'can_approve_vouchers' => true,
            'voucher_permissions_json' => [
                '*' => ['read' => true, 'create' => true, 'edit' => true, 'cancel' => true, 'approve' => true],
            ],
        ],
        'accountant' => [
            'can_view_pnl' => true,
            'can_view_balance_sheet' => true,
            'can_view_trial_balance' => true,
            'can_view_purchase_cost' => true,
            'can_view_cash_bank' => true,
            'can_manage_backups' => true,
            'can_approve_vouchers' => true,
            'voucher_permissions_json' => [
                '*' => ['read' => true, 'create' => true, 'edit' => true, 'cancel' => false, 'approve' => true],
            ],
        ],
        'sales_staff' => [
            'can_view_pnl' => false,
            'can_view_balance_sheet' => false,
            'can_view_trial_balance' => false,
            'can_view_purchase_cost' => false,
            'can_view_cash_bank' => false,
            'can_manage_backups' => false,
            'can_approve_vouchers' => false,
            'voucher_permissions_json' => [
                'sales' => ['read' => true, 'create' => true, 'edit' => false, 'cancel' => false, 'approve' => false, 'requires_approval' => true],
                'quotation' => ['read' => true, 'create' => true, 'edit' => true, 'cancel' => false, 'approve' => false],
                'sales_order' => ['read' => true, 'create' => true, 'edit' => false, 'cancel' => false, 'approve' => false, 'requires_approval' => true],
                'receipt' => ['read' => true, 'create' => true, 'edit' => false, 'cancel' => false, 'approve' => false, 'requires_approval' => true],
            ],
        ],
        'viewer' => [
            'can_view_pnl' => false,
            'can_view_balance_sheet' => false,
            'can_view_trial_balance' => false,
            'can_view_purchase_cost' => false,
            'can_view_cash_bank' => false,
            'can_manage_backups' => false,
            'can_approve_vouchers' => false,
            'voucher_permissions_json' => [
                '*' => ['read' => true, 'create' => false, 'edit' => false, 'cancel' => false, 'approve' => false],
            ],
        ],
    ];

    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected AdminRepository $adminRepository,
        protected TallyLedgerRepository $ledgerRepository,
        protected TallyStockGroupRepository $stockGroupRepository,
    ) {}

    /**
     * Display the Multi-Company Team Access RBAC matrix and preset assignment editor.
     */
    public function index(Request $request): View
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'team');

        $assignments = $company
            ? $this->accessRepository->getModel()->newQuery()
                ->with('admin.role')
                ->where('tally_company_id', $company->id)
                ->orderBy('id')
                ->get()
            : collect();

        $admins = $this->adminRepository->getModel()
            ->newQuery()
            ->with('role')
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role_id', 'status']);

        $ledgerGroups = $company
            ? $this->ledgerRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->whereNotNull('parent_group')
                ->distinct()
                ->orderBy('parent_group')
                ->pluck('parent_group')
                ->values()
                ->all()
            : [];

        $stockGroups = $company
            ? $this->stockGroupRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->pluck('name')
                ->values()
                ->all()
            : [];

        return view('tally_sync::admin.team-access.index', array_merge($chrome, [
            'assignments' => $assignments,
            'admins' => $admins,
            'ledgerGroups' => $ledgerGroups,
            'stockGroups' => $stockGroups,
            'voucherTypes' => OutboxWriteService::VOUCHER_ENTITY_TYPES,
        ]));
    }

    /**
     * Upsert a team member's per-company RBAC preset or granular capabilities.
     */
    public function update(UpdateTeamAccessRequest $request): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        if (! $company) {
            abort(422, 'No active Tally company selected.');
        }

        $this->assertCanManageTeam($request);

        $validated = $request->validated();

        $preset = (string) $validated['role_preset'];

        $defaults = self::ROLE_PRESETS[$preset] ?? self::ROLE_PRESETS['viewer'];

        $attributes = [
            'tally_company_id' => (int) $company->id,
            'admin_id' => (int) $validated['admin_id'],
            'role_preset' => $preset,
            'can_view_pnl' => $preset === 'custom'
                ? (bool) ($validated['can_view_pnl'] ?? false)
                : (bool) $defaults['can_view_pnl'],
            'can_view_balance_sheet' => $preset === 'custom'
                ? (bool) ($validated['can_view_balance_sheet'] ?? false)
                : (bool) $defaults['can_view_balance_sheet'],
            'can_view_trial_balance' => $preset === 'custom'
                ? (bool) ($validated['can_view_trial_balance'] ?? false)
                : (bool) $defaults['can_view_trial_balance'],
            'can_view_purchase_cost' => $preset === 'custom'
                ? (bool) ($validated['can_view_purchase_cost'] ?? false)
                : (bool) $defaults['can_view_purchase_cost'],
            'can_view_cash_bank' => $preset === 'custom'
                ? (bool) ($validated['can_view_cash_bank'] ?? false)
                : (bool) $defaults['can_view_cash_bank'],
            'can_manage_backups' => $preset === 'custom'
                ? (bool) ($validated['can_manage_backups'] ?? false)
                : (bool) $defaults['can_manage_backups'],
            'can_approve_vouchers' => $preset === 'custom'
                ? (bool) ($validated['can_approve_vouchers'] ?? false)
                : (bool) $defaults['can_approve_vouchers'],
            'voucher_permissions_json' => $preset === 'custom'
                ? ($validated['voucher_permissions_json'] ?? $defaults['voucher_permissions_json'])
                : $defaults['voucher_permissions_json'],
            'allowed_ledger_groups_json' => $validated['allowed_ledger_groups_json'] ?? null,
            'allowed_stock_groups_json' => $validated['allowed_stock_groups_json'] ?? null,
        ];

        $existing = $this->accessRepository->findForCompanyAndAdmin(
            (int) $company->id,
            (int) $validated['admin_id']
        );

        $record = $existing instanceof TallyCompanyUserAccess
            ? $this->accessRepository->update($attributes, (int) $existing->id)
            : $this->accessRepository->create($attributes);

        $message = tally_t('tally_sync::app.team.saved');

        if ($request->expectsJson()) {
            return response()->json([
                'access' => $record,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Remove a staff member's access assignment for the active Tally company.
     */
    public function destroy(Request $request, int $accessId): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $this->assertCanManageTeam($request);

        $record = $this->accessRepository->getModel()
            ->newQuery()
            ->where('tally_company_id', $company?->id ?? 0)
            ->where('id', $accessId)
            ->first();

        if (! $record instanceof TallyCompanyUserAccess) {
            abort(404, 'Team access record not found.');
        }

        $this->accessRepository->delete((int) $record->id);

        $message = tally_t('tally_sync::app.team.removed');

        if ($request->expectsJson()) {
            return response()->json(['deleted' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    /**
     * Ensure only Super Admin or Company Owners can modify per-company RBAC assignments.
     */
    protected function assertCanManageTeam(Request $request): void
    {
        if ($this->isSuperAdmin()) {
            return;
        }

        $access = $request->attributes->get('tally_company_access');

        if (
            ! $access instanceof TallyCompanyUserAccess
            || $access->role_preset !== 'owner'
        ) {
            abort(403, 'Only Super Admin or Company Owners can modify team access.');
        }
    }
}
