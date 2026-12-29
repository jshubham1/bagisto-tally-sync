<?php

namespace OpenTally\BagistoTallySync\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Services\OutboxWriteService;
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
     * Default voucher capability fallback matrix when voucher_permissions_json is null.
     *
     * @var array<string, array<string, array<string, bool>>>
     */
    protected const PRESET_VOUCHER_FALLBACKS = [
        'owner' => [
            '*' => ['read' => true, 'create' => true, 'edit' => true, 'cancel' => true, 'approve' => true],
        ],
        'accountant' => [
            '*' => ['read' => true, 'create' => true, 'edit' => true, 'cancel' => true, 'approve' => true],
        ],
        'sales_staff' => [
            'sales' => ['read' => true, 'create' => true, 'edit' => false, 'cancel' => false, 'approve' => false],
            'quotation' => ['read' => true, 'create' => true, 'edit' => true, 'cancel' => false, 'approve' => false],
            'sales_order' => ['read' => true, 'create' => true, 'edit' => false, 'cancel' => false, 'approve' => false],
            'receipt' => ['read' => true, 'create' => true, 'edit' => false, 'cancel' => false, 'approve' => false],
        ],
        'viewer' => [
            '*' => ['read' => true, 'create' => false, 'edit' => false, 'cancel' => false, 'approve' => false],
        ],
    ];

    /**
     * Create a new middleware instance.
     */
    public function __construct(
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
    ) {}

    /**
     * Resolve the active non-super-admin company access assignment bound to a request.
     */
    public static function resolveActiveAccess(Request $request): ?TallyCompanyUserAccess
    {
        $admin = auth()->guard('admin')->user();

        if ($admin?->role?->permission_type === 'all') {
            return null;
        }

        $bound = $request->attributes->get('tally_company_access');

        if ($bound instanceof TallyCompanyUserAccess) {
            return $bound;
        }

        if (! $admin) {
            return null;
        }

        $companyId = $request->attributes->get('tally_active_company_id')
            ?? $request->input('company_id')
            ?? $request->input('tally_company_id')
            ?? ($request->hasSession() ? $request->session()->get('tally_active_company_id') : null);

        if (
            ! is_numeric($companyId)
            || (int) $companyId <= 0
        ) {
            return null;
        }

        $access = app(TallyCompanyUserAccessRepository::class)
            ->findForCompanyAndAdmin((int) $companyId, (int) $admin->id);

        if ($access instanceof TallyCompanyUserAccess) {
            $request->attributes->set('tally_company_access', $access);
        }

        return $access instanceof TallyCompanyUserAccess ? $access : null;
    }

    /**
     * Determine whether the caller may inspect purchase costs, stock rates, and closing valuations.
     */
    public static function canViewPurchaseCost(?TallyCompanyUserAccess $access): bool
    {
        if (! $access instanceof TallyCompanyUserAccess) {
            return true;
        }

        return (bool) $access->can_view_purchase_cost;
    }

    /**
     * Return the normalized allowlist of ledger groups, or null when unrestricted.
     *
     * @return array<int, string>|null
     */
    public static function allowedLedgerGroups(?TallyCompanyUserAccess $access): ?array
    {
        if (! $access instanceof TallyCompanyUserAccess) {
            return null;
        }

        return self::normalizeGroupList($access->allowed_ledger_groups_json);
    }

    /**
     * Return the normalized allowlist of stock groups, or null when unrestricted.
     *
     * @return array<int, string>|null
     */
    public static function allowedStockGroups(?TallyCompanyUserAccess $access): ?array
    {
        if (! $access instanceof TallyCompanyUserAccess) {
            return null;
        }

        return self::normalizeGroupList($access->allowed_stock_groups_json);
    }

    /**
     * Check whether any candidate group label matches a normalized group allowlist.
     *
     * @param  array<int, string>|null  $allowedGroups
     * @param  array<int, string|null>  $candidates
     */
    public static function matchesAllowedGroup(?array $allowedGroups, array $candidates): bool
    {
        if ($allowedGroups === null) {
            return true;
        }

        $allowedSet = array_flip(array_map(static fn (string $g): string => strtolower($g), $allowedGroups));

        foreach ($candidates as $candidate) {
            if (
                is_string($candidate)
                && trim($candidate) !== ''
                && isset($allowedSet[strtolower(trim($candidate))])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether an access row grants voucher:<type>:<action> capability.
     */
    public static function allowsVoucherAction(?TallyCompanyUserAccess $access, string $voucherType, string $action): bool
    {
        if (! $access instanceof TallyCompanyUserAccess) {
            return true;
        }

        if ($access->role_preset === 'owner') {
            return true;
        }

        $matrix = is_array($access->voucher_permissions_json)
            ? $access->voucher_permissions_json
            : (self::PRESET_VOUCHER_FALLBACKS[(string) $access->role_preset] ?? []);

        $normalizedType = strtolower(trim($voucherType));

        $normalizedAction = strtolower(trim($action));

        return (bool) (
            ($matrix[$normalizedType][$normalizedAction] ?? false)
            || ($matrix[$normalizedType]['*'] ?? false)
            || ($matrix['*'][$normalizedAction] ?? false)
            || ($matrix['*']['*'] ?? false)
        );
    }

    /**
     * Return allowed voucher types for an action, or null when all voucher types are permitted.
     *
     * @return array<int, string>|null
     */
    public static function allowedVoucherTypesForAction(?TallyCompanyUserAccess $access, string $action = 'read'): ?array
    {
        if (! $access instanceof TallyCompanyUserAccess) {
            return null;
        }

        if ($access->role_preset === 'owner') {
            return null;
        }

        $matrix = is_array($access->voucher_permissions_json)
            ? $access->voucher_permissions_json
            : (self::PRESET_VOUCHER_FALLBACKS[(string) $access->role_preset] ?? []);

        $normalizedAction = strtolower(trim($action));

        if (
            ($matrix['*'][$normalizedAction] ?? false)
            || ($matrix['*']['*'] ?? false)
        ) {
            return null;
        }

        $allowed = [];

        foreach (OutboxWriteService::VOUCHER_ENTITY_TYPES as $type) {
            if (self::allowsVoucherAction($access, $type, $normalizedAction)) {
                $allowed[] = $type;
            }
        }

        return $allowed;
    }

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
     * Normalize an optional group allowlist JSON payload into unique trimmed strings.
     *
     * @return array<int, string>|null
     */
    protected static function normalizeGroupList(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $cleaned = [];

        foreach ($raw as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $trimmed = trim($entry);

            if ($trimmed !== '') {
                $cleaned[] = $trimmed;
            }
        }

        $unique = array_values(array_unique($cleaned));

        return $unique === [] ? null : $unique;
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

            return self::allowsVoucherAction($access, $parts[1], $parts[2]);
        }

        return false;
    }
}
