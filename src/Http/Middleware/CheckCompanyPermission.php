<?php

namespace OpenTally\BagistoTallySync\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use Symfony\Component\HttpFoundation\Response;

class CheckCompanyPermission
{
    /**
     * Boolean capability columns supported on tally_company_user_access.
     *
     * @var array<int, string>
     */
    protected const CAPABILITY_COLUMNS = [
        'can_view_pnl',
        'can_view_balance_sheet',
        'can_view_trial_balance',
        'can_view_purchase_cost',
        'can_view_cash_bank',
        'can_manage_backups',
        'can_approve_vouchers',
    ];

    /**
     * Create a new middleware instance.
     */
    public function __construct(
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
    ) {}

    /**
     * Enforce Super Admin bypass and fail-closed per-company RBAC permissions.
     */
    public function handle(Request $request, Closure $next, ?string $permission = null): Response
    {
        $admin = auth()->guard('admin')->user();

        if (! $admin) {
            abort(403, 'Unauthorized.');
        }

        if ($admin->role?->permission_type === 'all') {
            return $next($request);
        }

        $companyId = $this->resolveCompanyId($request, (int) $admin->id);

        if ($companyId === null) {
            abort(403, 'Company access is required.');
        }

        $access = $this->accessRepository->findForCompanyAndAdmin($companyId, (int) $admin->id);

        if (! $access) {
            abort(403, 'You do not have access to this Tally company.');
        }

        if (
            $permission !== null
            && ! $this->grantsPermission($access, $permission)
        ) {
            abort(403, 'Insufficient Tally company permission.');
        }

        $request->attributes->set('tally_company_access', $access);

        return $next($request);
    }

    /**
     * Resolve the targeted company identifier from route, input, session, or admin preferences.
     */
    protected function resolveCompanyId(Request $request, int $adminId): ?int
    {
        $routeValue = $request->route('companyId')
            ?? $request->route('tallyCompany')
            ?? $request->route('company');

        if (
            is_numeric($routeValue)
            && (int) $routeValue > 0
        ) {
            return (int) $routeValue;
        }

        $inputValue = $request->input('tally_company_id') ?? $request->input('company_id');

        if (
            is_numeric($inputValue)
            && (int) $inputValue > 0
        ) {
            return (int) $inputValue;
        }

        $sessionValue = $request->hasSession()
            ? $request->session()->get('tally_active_company_id')
            : null;

        if (
            is_numeric($sessionValue)
            && (int) $sessionValue > 0
        ) {
            return (int) $sessionValue;
        }

        $preference = $this->preferenceRepository->findForAdmin($adminId);

        if (
            $preference
            && $preference->default_company_id !== null
        ) {
            return (int) $preference->default_company_id;
        }

        return null;
    }

    /**
     * Determine whether an access row grants a boolean flag or voucher capability.
     */
    protected function grantsPermission(TallyCompanyUserAccess $access, string $permission): bool
    {
        if (in_array($permission, self::CAPABILITY_COLUMNS, true)) {
            return (bool) $access->getAttribute($permission);
        }

        if (str_starts_with($permission, 'voucher:')) {
            $parts = explode(':', $permission);

            if (count($parts) !== 3) {
                return false;
            }

            if ($access->role_preset === 'owner') {
                return true;
            }

            $matrix = is_array($access->voucher_permissions_json)
                ? $access->voucher_permissions_json
                : [];

            $voucherType = $parts[1];

            $action = $parts[2];

            return (bool) (
                ($matrix[$voucherType][$action] ?? false)
                || ($matrix['*'][$action] ?? false)
                || ($matrix['*']['*'] ?? false)
            );
        }

        return false;
    }
}
