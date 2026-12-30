<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\DataGrids\SyncRunDataGrid;
use OpenTally\BagistoTallySync\Http\Requests\GeneratePairingCodeRequest;
use OpenTally\BagistoTallySync\Http\Requests\UpdateCompanySettingsRequest;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyAgentRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyGodownRepository;
use OpenTally\BagistoTallySync\Repositories\TallyLedgerRepository;
use OpenTally\BagistoTallySync\Repositories\TallyPairingCodeRepository;
use OpenTally\BagistoTallySync\Services\OutboxWriteService;
use OpenTally\BagistoTallySync\Services\PairingService;
use OpenTally\BagistoTallySync\Services\ReportSnapshotService;
use OpenTally\BagistoTallySync\Services\TokenRotationService;

class PairingController extends TallyAdminController
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected TallyAgentRepository $agentRepository,
        protected TallyPairingCodeRepository $pairingCodeRepository,
        protected TallyLedgerRepository $ledgerRepository,
        protected TallyGodownRepository $godownRepository,
        protected PairingService $pairingService,
        protected TokenRotationService $tokenRotationService,
        protected ReportSnapshotService $reportSnapshotService,
    ) {}

    /**
     * Display the 1-Click Pairing & Connector Console with 4-point live diagnostics and policy matrix.
     */
    public function index(Request $request): View|JsonResponse
    {
        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $company = $this->pickCompanyFromCollection(
            $request,
            $accessible,
            $this->extractExplicitCompanyId($request),
            $this->preferenceRepository
        );

        if ($company) {
            $this->bindActiveCompany($request, $company);
        }

        if ($request->ajax()) {
            return datagrid(SyncRunDataGrid::class)->process();
        }

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'setup');

        $agents = $this->listVisibleAgents($accessible);

        $ledgers = $company
            ? $this->ledgerRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->get(['id', 'tally_guid', 'name', 'primary_group'])
            : collect();

        $godowns = $company
            ? $this->godownRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereNull('deleted_in_tally_at')
                ->orderBy('name')
                ->get(['id', 'tally_guid', 'name'])
            : collect();

        $writePolicy = array_merge(
            (array) config('tally-sync.default_write_policy', []),
            is_array($company?->write_policy_json) ? $company->write_policy_json : []
        );

        $writePolicy['voucher_modes'] = array_merge(
            (array) config('tally-sync.default_write_policy.voucher_modes', []),
            (array) ($writePolicy['voucher_modes'] ?? [])
        );

        return view('tally_sync::admin.setup.index', array_merge($chrome, [
            'agents' => $agents,
            'downloadUrl' => (string) config('tally-sync.agent_download_url'),
            'serverUrl' => rtrim(url('/'), '/'),
            'voucherTypes' => OutboxWriteService::VOUCHER_ENTITY_TYPES,
            'writePolicy' => $writePolicy,
            'companySettings' => is_array($company?->settings_json) ? $company->settings_json : [],
            'ledgers' => $ledgers,
            'godowns' => $godowns,
            'latestPairing' => $request->hasSession() ? $request->session()->get('tally_latest_pairing') : null,
        ]));
    }

    /**
     * Return live JSON status for 3-second polling of pairing completion, diagnostics, and agents.
     */
    public function status(Request $request): JsonResponse
    {
        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $agents = $this->listVisibleAgents($accessible);

        $activeCodeCount = $this->pairingCodeRepository->getModel()
            ->newQuery()
            ->whereNull('consumed_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->count();

        return response()->json([
            'active_pairing_codes' => $activeCodeCount,
            'agents' => $agents->map(static fn ($agent): array => [
                'id' => (int) $agent->id,
                'name' => $agent->name,
                'machine_name' => $agent->machine_name,
                'agent_version' => $agent->agent_version,
                'tally_app_name' => $agent->tally_app_name,
                'tally_version' => $agent->tally_version,
                'tally_edition' => $agent->tally_edition,
                'is_educational_mode' => (bool) $agent->is_educational_mode,
                'status' => $agent->status,
                'last_heartbeat_at' => $agent->last_heartbeat_at?->toIso8601String(),
                'diagnostics' => is_array($agent->diagnostics_json) ? $agent->diagnostics_json : [],
            ])->values()->all(),
            'companies' => $accessible->map(static fn ($company): array => [
                'id' => (int) $company->id,
                'name' => $company->name,
                'company_number' => $company->company_number,
                'is_sandbox' => (bool) $company->is_sandbox,
                'book_mode' => $company->bookMode(),
                'is_non_gst_book' => $company->isNonGstBook(),
                'source_port' => $company->sourcePort(),
                'source_label' => $company->sourceLabel(),
                'last_master_alter_id' => (int) $company->last_master_alter_id,
                'last_voucher_alter_id' => (int) $company->last_voucher_alter_id,
                'last_synced_at' => $company->last_synced_at?->toIso8601String(),
                'last_reconciled_at' => $company->last_reconciled_at?->toIso8601String(),
            ])->values()->all(),
        ]);
    }

    /**
     * Generate a one-time XXXX-XXXX pairing code, local deep link, and server|code string.
     */
    public function generateCode(GeneratePairingCodeRequest $request): JsonResponse|RedirectResponse
    {
        $admin = auth()->guard('admin')->user();

        $generated = $this->pairingService->generateCode(
            (int) $admin->id,
            $request->validated('agent_label')
        );

        $serverUrl = rtrim(url('/'), '/');

        $deepLink = sprintf(
            'http://127.0.0.1:19450/pair?server=%s&code=%s',
            rawurlencode($serverUrl),
            rawurlencode($generated['code'])
        );

        $payload = [
            'code' => $generated['code'],
            'expires_at' => $generated['expires_at'],
            'ttl_seconds' => (int) config('tally-sync.pairing.ttl_minutes', 10) * 60,
            'server_url' => $serverUrl,
            'pair_string' => "{$serverUrl}|{$generated['code']}",
            'deep_link' => $deepLink,
            'message' => tally_t('tally_sync::app.setup.code-generated'),
        ];

        if ($request->hasSession()) {
            $request->session()->put('tally_latest_pairing', $payload);
        }

        if ($request->expectsJson()) {
            return response()->json($payload, 201);
        }

        return redirect()
            ->route('admin.tally_sync.setup.index')
            ->with('success', $payload['message']);
    }

    /**
     * Trigger immediate sync, reconciliation, or authoritative report refresh on the linked connector.
     */
    public function forceSync(Request $request): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        if (! $company) {
            abort(404, 'No linked Tally company found.');
        }

        $action = (string) $request->input('action', 'sync');

        if ($company->tally_agent_id !== null) {
            $this->agentRepository->update([
                'force_sync_requested_at' => now(),
            ], (int) $company->tally_agent_id);
        }

        if ($action === 'reports') {
            $this->reportSnapshotService->requestRefresh($company);
        }

        $message = tally_t('tally_sync::app.setup.sync-triggered');

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 'queued',
                'action' => $action,
                'company_id' => (int) $company->id,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Serve the SyncRunDataGrid AJAX feed for the active company.
     */
    public function syncRuns(Request $request): JsonResponse
    {
        $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        return datagrid(SyncRunDataGrid::class)->process();
    }

    /**
     * Update safe company write policies, period locks, sandbox toggle, and default ledger GUIDs.
     */
    public function updatePolicy(UpdateCompanySettingsRequest $request): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        if (! $company) {
            abort(404, 'No linked Tally company found.');
        }

        $validated = $request->validated();

        if (
            (
                array_key_exists('allow_cancel_external_vouchers', $validated)
                || array_key_exists('auto_sync_price', $validated)
            )
            && ! $this->isSuperAdmin()
        ) {
            abort(403, 'Super Admin authorization is required for external cancel or price sync toggles.');
        }

        $existingPolicy = is_array($company->write_policy_json) ? $company->write_policy_json : [];

        $existingModes = is_array($existingPolicy['voucher_modes'] ?? null)
            ? $existingPolicy['voucher_modes']
            : (array) config('tally-sync.default_write_policy.voucher_modes', []);

        $newModes = array_merge($existingModes, (array) ($validated['voucher_modes'] ?? []));
        $newModes['quotation'] = 'optional';

        $updatedPolicy = array_merge($existingPolicy, [
            'default_posting_mode' => $validated['default_posting_mode'] ?? ($existingPolicy['default_posting_mode'] ?? 'optional'),
            'require_two_step_approval_above_paise' => array_key_exists('require_two_step_approval_above_paise', $validated)
                ? (int) $validated['require_two_step_approval_above_paise']
                : (int) ($existingPolicy['require_two_step_approval_above_paise'] ?? 0),
            'round_off_limit_paise' => array_key_exists('round_off_limit_paise', $validated)
                ? (int) $validated['round_off_limit_paise']
                : (int) ($existingPolicy['round_off_limit_paise'] ?? 100),
            'voucher_modes' => $newModes,
        ]);

        if (
            array_key_exists('allow_cancel_external_vouchers', $validated)
            && $this->isSuperAdmin()
        ) {
            $updatedPolicy['allow_cancel_external_vouchers'] = (bool) $validated['allow_cancel_external_vouchers'];
        }

        $existingSettings = is_array($company->settings_json) ? $company->settings_json : [];

        $settingKeys = [
            'book_mode',
            'upi_vpa',
            'default_sales_ledger_guid',
            'default_purchase_ledger_guid',
            'default_cgst_ledger_guid',
            'default_sgst_ledger_guid',
            'default_igst_ledger_guid',
            'default_bank_ledger_guid',
            'default_round_off_ledger_guid',
            'default_godown_guid',
        ];

        foreach ($settingKeys as $key) {
            if (array_key_exists($key, $validated)) {
                $existingSettings[$key] = $validated[$key];
            }
        }

        $updateData = [
            'min_writable_date' => array_key_exists('min_writable_date', $validated)
                ? $validated['min_writable_date']
                : $company->min_writable_date?->format('Y-m-d'),
            'write_policy_json' => $updatedPolicy,
            'settings_json' => $existingSettings,
        ];

        if (array_key_exists('is_sandbox', $validated)) {
            $updateData['is_sandbox'] = (bool) $validated['is_sandbox'];
        }

        if (array_key_exists('sync_enabled', $validated)) {
            $updateData['sync_enabled'] = (bool) $validated['sync_enabled'];
        }

        $this->companyRepository->update($updateData, (int) $company->id);

        $message = tally_t('tally_sync::app.setup.settings-saved');

        if ($request->expectsJson()) {
            return response()->json([
                'company_id' => (int) $company->id,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Request dual-credential token rotation for a paired agent (Super Admin only).
     */
    public function rotateToken(Request $request, int $agentId): JsonResponse|RedirectResponse
    {
        $this->requireSuperAdmin();

        $agent = $this->agentRepository->findOrFail($agentId);

        $this->tokenRotationService->requestRotation($agent);

        $message = tally_t('tally_sync::app.setup.rotate-queued');

        if ($request->expectsJson()) {
            return response()->json([
                'agent_id' => (int) $agent->id,
                'rotation_requested' => true,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Immediately revoke active and grace credentials for a paired agent (Super Admin only).
     */
    public function revokeAgent(Request $request, int $agentId): JsonResponse|RedirectResponse
    {
        $this->requireSuperAdmin();

        $agent = $this->agentRepository->findOrFail($agentId);

        $this->tokenRotationService->revoke($agent);

        $message = tally_t('tally_sync::app.setup.agent-revoked');

        if ($request->expectsJson()) {
            return response()->json([
                'agent_id' => (int) $agent->id,
                'status' => 'revoked',
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Return agents visible to the signed-in admin based on Super Admin or linked company access.
     */
    protected function listVisibleAgents(Collection $accessibleCompanies): Collection
    {
        if ($this->isSuperAdmin()) {
            return $this->agentRepository->getModel()
                ->newQuery()
                ->orderByDesc('id')
                ->get();
        }

        $agentIds = $accessibleCompanies
            ->pluck('tally_agent_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $adminId = (int) auth()->guard('admin')->id();

        return $this->agentRepository->getModel()
            ->newQuery()
            ->where(static function ($query) use ($agentIds, $adminId): void {
                $query->where('created_by_admin_id', $adminId);

                if ($agentIds !== []) {
                    $query->orWhereIn('id', $agentIds);
                }
            })
            ->orderByDesc('id')
            ->get();
    }
}
