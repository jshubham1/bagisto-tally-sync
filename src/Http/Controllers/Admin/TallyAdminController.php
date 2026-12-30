<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;
use OpenTally\BagistoTallySync\Http\Middleware\CheckCompanyPermission;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Support\TallyLocale;
use Symfony\Component\HttpFoundation\Response;

abstract class TallyAdminController extends Controller
{
    /**
     * Return the currently authenticated Bagisto admin user, if any.
     */
    protected function currentAdmin(): mixed
    {
        return auth()->guard('admin')->user();
    }

    /**
     * Determine whether the signed-in admin holds Super Admin all-permissions access.
     */
    protected function isSuperAdmin(): bool
    {
        return auth()->guard('admin')->user()?->role?->permission_type === 'all';
    }

    /**
     * Enforce Super Admin authorization on destructive or high-privilege actions.
     */
    protected function requireSuperAdmin(): void
    {
        abort_unless(
            auth()->guard('admin')->user()?->role?->permission_type === 'all',
            403,
            'Super Admin authorization is required.'
        );
    }

    /**
     * Return all Tally companies the signed-in admin is authorized to view.
     */
    protected function accessibleCompanies(
        TallyCompanyRepository $companyRepository,
        TallyCompanyUserAccessRepository $accessRepository,
    ): Collection {
        if ($this->isSuperAdmin()) {
            return $companyRepository->getModel()
                ->newQuery()
                ->with('agent')
                ->orderBy('id')
                ->get();
        }

        $admin = $this->currentAdmin();

        if (! $admin) {
            return collect();
        }

        $companyIds = $accessRepository->getModel()
            ->newQuery()
            ->where('admin_id', (int) $admin->id)
            ->pluck('tally_company_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if ($companyIds === []) {
            return collect();
        }

        return $companyRepository->getModel()
            ->newQuery()
            ->with('agent')
            ->whereIn('id', $companyIds)
            ->orderBy('id')
            ->get();
    }

    /**
     * Resolve and enforce CheckCompanyPermission for the active Tally company on this request.
     */
    protected function resolveAuthorizedCompany(
        Request $request,
        TallyCompanyRepository $companyRepository,
        TallyCompanyUserAccessRepository $accessRepository,
        TallyAdminPreferenceRepository $preferenceRepository,
        ?string $capability = null,
        bool $allowEmptyWhenNoCompanies = true,
    ): ?TallyCompany {
        $accessible = $this->accessibleCompanies($companyRepository, $accessRepository);

        $explicitId = $this->extractExplicitCompanyId($request);

        if ($this->isSuperAdmin()) {
            $company = $this->pickCompanyFromCollection($request, $accessible, $explicitId, $preferenceRepository);

            if ($company instanceof TallyCompany) {
                $this->bindActiveCompany($request, $company);
            }

            return $company;
        }

        $totalCompanies = $companyRepository->getModel()->newQuery()->count();

        if (
            $totalCompanies === 0
            && $allowEmptyWhenNoCompanies
            && $capability === null
        ) {
            return null;
        }

        if ($explicitId === null) {
            $fallback = $this->pickCompanyFromCollection($request, $accessible, null, $preferenceRepository);

            if ($fallback instanceof TallyCompany) {
                $request->merge(['company_id' => (int) $fallback->id]);
            }
        }

        app(CheckCompanyPermission::class)->handle(
            $request,
            static fn (): Response => response(''),
            $capability
        );

        $resolvedId = $this->extractExplicitCompanyId($request)
            ?? ($request->hasSession() ? $request->session()->get('tally_active_company_id') : null);

        $company = $accessible->firstWhere('id', (int) $resolvedId)
            ?? $accessible->first();

        if (! $company instanceof TallyCompany) {
            abort(403, 'You do not have access to this Tally company.');
        }

        $this->bindActiveCompany($request, $company);

        return $company;
    }

    /**
     * Build shared header chrome variables including freshness, sandbox banner, switcher, and locale.
     *
     * @return array<string, mixed>
     */
    protected function buildChromeContext(
        Request $request,
        ?TallyCompany $company,
        Collection $accessibleCompanies,
        string $activeHub,
        ?TallyCompanyUserAccess $companyAccess = null,
    ): array {
        $resolvedAccess = $companyAccess ?? $request->attributes->get('tally_company_access');

        return [
            'activeCompany' => $company,
            'accessibleCompanies' => $accessibleCompanies,
            'showCompanySwitcher' => $accessibleCompanies->count() >= 2,
            'isSandbox' => (bool) ($company?->is_sandbox ?? false),
            'isSuperAdmin' => $this->isSuperAdmin(),
            'uiLocale' => TallyLocale::code(),
            'freshness' => $this->computeFreshness($company),
            'activeHub' => $activeHub,
            'companyAccess' => $resolvedAccess instanceof TallyCompanyUserAccess ? $resolvedAccess : null,
            'bookMode' => $company?->bookMode() ?? 'gst',
            'isNonGstBook' => (bool) ($company?->isNonGstBook() ?? false),
            'sourcePort' => $company?->sourcePort(),
            'sourceLabel' => $company?->sourceLabel(),
        ];
    }

    /**
     * Compute honest Green, Amber, or Red connector freshness state for a Tally company.
     *
     * @return array{state: string, label: string, last_synced_text: string, dot_class: string, pill_class: string}
     */
    protected function computeFreshness(?TallyCompany $company): array
    {
        $offlineMinutes = (int) config('tally-sync.security.heartbeat_offline_minutes', 10);

        $agent = $company?->agent;

        $lastSyncedText = $company?->last_synced_at
            ? tally_t('tally_sync::app.dashboard.last-synced', ['time' => $company->last_synced_at->diffForHumans()])
            : tally_t('tally_sync::app.common.never-synced');

        if (
            ! $agent instanceof TallyAgent
            || $agent->status !== 'online'
            || $agent->last_heartbeat_at === null
            || $agent->last_heartbeat_at->lt(now()->subMinutes($offlineMinutes))
        ) {
            return [
                'state' => 'offline',
                'label' => tally_t('tally_sync::app.dashboard.freshness-offline'),
                'last_synced_text' => $lastSyncedText,
                'dot_class' => 'bg-rose-500',
                'pill_class' => 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-900/60 dark:bg-rose-950/50 dark:text-rose-200',
            ];
        }

        if (
            $company?->last_synced_at === null
            || $company->last_synced_at->lt(now()->subMinutes(15))
        ) {
            return [
                'state' => 'stale',
                'label' => tally_t('tally_sync::app.dashboard.freshness-stale'),
                'last_synced_text' => $lastSyncedText,
                'dot_class' => 'bg-amber-500',
                'pill_class' => 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/50 dark:text-amber-200',
            ];
        }

        return [
            'state' => 'live',
            'label' => tally_t('tally_sync::app.dashboard.freshness-live'),
            'last_synced_text' => $lastSyncedText,
            'dot_class' => 'bg-emerald-500',
            'pill_class' => 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-950/50 dark:text-emerald-200',
        ];
    }

    /**
     * Extract an explicitly provided company ID from route parameters or query/body inputs.
     */
    protected function extractExplicitCompanyId(Request $request): ?int
    {
        $raw = $request->route('companyId')
            ?? $request->route('tallyCompany')
            ?? $request->route('company')
            ?? $request->input('company_id')
            ?? $request->input('tally_company_id');

        if (
            is_numeric($raw)
            && (int) $raw > 0
        ) {
            return (int) $raw;
        }

        return null;
    }

    /**
     * Pick the active company from an authorized collection using request, session, or preference.
     */
    protected function pickCompanyFromCollection(
        Request $request,
        Collection $accessible,
        ?int $explicitId,
        TallyAdminPreferenceRepository $preferenceRepository,
    ): ?TallyCompany {
        if ($accessible->isEmpty()) {
            return null;
        }

        if ($explicitId !== null) {
            $match = $accessible->firstWhere('id', $explicitId);

            if ($match instanceof TallyCompany) {
                return $match;
            }
        }

        if ($request->hasSession()) {
            $sessionId = $request->session()->get('tally_active_company_id');

            if (is_numeric($sessionId)) {
                $match = $accessible->firstWhere('id', (int) $sessionId);

                if ($match instanceof TallyCompany) {
                    return $match;
                }
            }
        }

        $admin = $this->currentAdmin();

        if ($admin) {
            $pref = $preferenceRepository->findForAdmin((int) $admin->id);

            if ($pref?->default_company_id !== null) {
                $match = $accessible->firstWhere('id', (int) $pref->default_company_id);

                if ($match instanceof TallyCompany) {
                    return $match;
                }
            }
        }

        $first = $accessible->first();

        return $first instanceof TallyCompany ? $first : null;
    }

    /**
     * Bind the resolved active company identifier onto the request attributes and session.
     */
    protected function bindActiveCompany(Request $request, TallyCompany $company): void
    {
        $request->attributes->set('tally_active_company_id', (int) $company->id);

        if ($request->hasSession()) {
            $request->session()->put('tally_active_company_id', (int) $company->id);
        }
    }
}
