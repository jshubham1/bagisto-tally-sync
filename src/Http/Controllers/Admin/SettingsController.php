<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\Http\Requests\UpdateCompanySettingsRequest;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyGodownRepository;
use OpenTally\BagistoTallySync\Repositories\TallyLedgerRepository;
use OpenTally\BagistoTallySync\Services\BackupService;
use OpenTally\BagistoTallySync\Services\OutboxWriteService;

class SettingsController extends TallyAdminController
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected TallyLedgerRepository $ledgerRepository,
        protected TallyGodownRepository $godownRepository,
        protected BackupService $backupService,
    ) {}

    /**
     * Render the advanced company settings and Super-Admin danger zone console.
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

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'setup');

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

        return view('tally_sync::admin.settings.index', array_merge($chrome, [
            'voucherTypes' => OutboxWriteService::VOUCHER_ENTITY_TYPES,
            'writePolicy' => $writePolicy,
            'companySettings' => is_array($company?->settings_json) ? $company->settings_json : [],
            'ledgers' => $ledgers,
            'godowns' => $godowns,
        ]));
    }

    /**
     * Persist advanced company write policy, sync toggles, and default master GUID mappings.
     */
    public function update(UpdateCompanySettingsRequest $request): JsonResponse|RedirectResponse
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
            abort(403, 'Super Admin authorization is required.');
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

        foreach ([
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
            'digest_email',
            'monthly_report_email',
        ] as $key) {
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

        if (
            array_key_exists('backup_enabled', $validated)
            || array_key_exists('backup_cadence', $validated)
            || array_key_exists('backup_time_ist', $validated)
        ) {
            $existingBackupPolicy = array_merge(
                (array) config('tally-sync.default_backup_policy', []),
                is_array($company->backup_policy_json) ? $company->backup_policy_json : []
            );

            if (array_key_exists('backup_enabled', $validated)) {
                $existingBackupPolicy['enabled'] = (bool) $validated['backup_enabled'];
            }

            if (isset($validated['backup_cadence'])) {
                $existingBackupPolicy['cadence'] = (string) $validated['backup_cadence'];
                $existingBackupPolicy['schedule'] = (string) $validated['backup_cadence'];
            }

            if (isset($validated['backup_time_ist'])) {
                $existingBackupPolicy['time_ist'] = (string) $validated['backup_time_ist'];
            }

            $updateData['backup_policy_json'] = $existingBackupPolicy;
        }

        foreach (['is_sandbox', 'sync_enabled', 'auto_sync_stock', 'auto_sync_hsn_gst'] as $flag) {
            if (array_key_exists($flag, $validated)) {
                $updateData[$flag] = (bool) $validated[$flag];
            }
        }

        if (
            array_key_exists('auto_sync_price', $validated)
            && $this->isSuperAdmin()
        ) {
            $updateData['auto_sync_price'] = (bool) $validated['auto_sync_price'];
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
     * Permanently purge a Tally company and all remote encrypted cloud backup blobs (Super Admin only).
     */
    public function purgeCompany(Request $request, int $companyId): JsonResponse|RedirectResponse
    {
        $this->requireSuperAdmin();

        $company = $this->companyRepository->findOrFail($companyId);

        $result = $this->backupService->purgeCompanyWithBackups($company);

        if (
            $request->hasSession()
            && (int) $request->session()->get('tally_active_company_id') === $companyId
        ) {
            $request->session()->forget('tally_active_company_id');
        }

        $message = tally_t('tally_sync::app.setup.company-purged', ['blobs' => $result['deleted_blobs']]);

        if ($request->expectsJson()) {
            return response()->json(array_merge($result, [
                'purged_company_id' => $companyId,
                'message' => $message,
            ]));
        }

        return redirect()
            ->route('admin.tally_sync.setup.index')
            ->with('success', $message);
    }
}
