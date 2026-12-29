<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\DataGrids\BackupDataGrid;
use OpenTally\BagistoTallySync\Exceptions\BackupException;
use OpenTally\BagistoTallySync\Http\Requests\PinBackupRequest;
use OpenTally\BagistoTallySync\Http\Requests\ShareBackupCaRequest;
use OpenTally\BagistoTallySync\Models\TallyBackupSnapshot;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyBackupSnapshotRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Services\BackupService;
use OpenTally\BagistoTallySync\Services\PdfRendererService;
use OpenTally\BagistoTallySync\Support\TallyLocale;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BackupController extends TallyAdminController
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected TallyBackupSnapshotRepository $snapshotRepository,
        protected BackupService $backupService,
        protected PdfRendererService $pdfRendererService,
    ) {}

    /**
     * Display the Encrypted Cloud Backups vault or serve BackupDataGrid AJAX rows.
     */
    public function index(Request $request): View|JsonResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        if ($request->ajax()) {
            return datagrid(BackupDataGrid::class)->process();
        }

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'backups');

        $snapshots = $company
            ? $this->snapshotRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->orderByDesc('id')
                ->limit(30)
                ->get()
            : collect();

        $canManageBackups = $this->isSuperAdmin()
            || (bool) ($chrome['companyAccess']?->can_manage_backups ?? false);

        $backupPolicy = array_merge(
            (array) config('tally-sync.default_backup_policy', []),
            is_array($company?->backup_policy_json) ? $company->backup_policy_json : []
        );

        return view('tally_sync::admin.backups.index', array_merge($chrome, [
            'snapshots' => $snapshots,
            'canManageBackups' => $canManageBackups,
            'backupDisk' => (string) config('tally-sync.backup_disk', 'private'),
            'backupPolicy' => $backupPolicy,
            'latestCaShare' => $request->hasSession() ? $request->session()->get('tally_latest_ca_share') : null,
        ]));
    }

    /**
     * Signal the linked Windows connector to capture a zero-torn safety backup immediately.
     */
    public function trigger(Request $request): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository,
            'can_manage_backups'
        );

        if (! $company) {
            abort(422, 'No active Tally company selected.');
        }

        $this->companyRepository->update([
            'backup_requested_at' => now(),
        ], (int) $company->id);

        $message = tally_t('tally_sync::app.backups.trigger-queued');

        if ($request->expectsJson()) {
            return response()->json([
                'company_id' => (int) $company->id,
                'backup_requested' => true,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Persist automated cloud backup schedule policy (enabled, cadence, and IST run time).
     */
    public function updatePolicy(Request $request): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository,
            'can_manage_backups'
        );

        if (! $company) {
            abort(422, 'No active Tally company selected.');
        }

        $validated = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'cadence' => ['required', 'string', 'in:daily,weekly,monthly,manual'],
            'time_ist' => ['nullable', 'string', 'regex:/^\d{2}:\d{2}$/'],
            'day_of_week' => ['nullable', 'integer', 'min:0', 'max:6'],
            'day_of_month' => ['nullable', 'integer', 'min:1', 'max:28'],
        ]);

        $existingPolicy = array_merge(
            (array) config('tally-sync.default_backup_policy', []),
            is_array($company->backup_policy_json) ? $company->backup_policy_json : []
        );

        $updatedPolicy = array_merge($existingPolicy, [
            'enabled' => array_key_exists('enabled', $validated)
                ? (bool) $validated['enabled']
                : ($validated['cadence'] !== 'manual'),
            'cadence' => (string) $validated['cadence'],
            'schedule' => (string) $validated['cadence'],
            'time_ist' => (string) ($validated['time_ist'] ?? $existingPolicy['time_ist'] ?? '02:00'),
        ]);

        if (array_key_exists('day_of_week', $validated)) {
            $updatedPolicy['day_of_week'] = $validated['day_of_week'];
        }

        if (array_key_exists('day_of_month', $validated)) {
            $updatedPolicy['day_of_month'] = $validated['day_of_month'];
        }

        $this->companyRepository->update([
            'backup_policy_json' => $updatedPolicy,
        ], (int) $company->id);

        $message = tally_t('tally_sync::app.setup.settings-saved');

        if ($request->expectsJson()) {
            return response()->json([
                'company_id' => (int) $company->id,
                'backup_policy' => $updatedPolicy,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Pin or unpin a verified backup snapshot with an optional custom retention label.
     */
    public function pin(PinBackupRequest $request, string $uuid): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository,
            'can_manage_backups'
        );

        $snapshot = $this->findCompanySnapshot($company?->id ?? 0, $uuid);

        $isPinned = (bool) $request->validated('is_pinned');

        $pinLabel = $request->validated('pin_label');

        $updated = $this->snapshotRepository->update([
            'is_pinned' => $isPinned,
            'pin_label' => $isPinned ? $pinLabel : null,
            'retention_tier' => $isPinned ? 'pinned' : 'daily',
        ], (int) $snapshot->id);

        $message = tally_t('tally_sync::app.backups.pin-updated');

        if ($request->expectsJson()) {
            return response()->json([
                'backup_uuid' => $updated->backup_uuid,
                'is_pinned' => (bool) $updated->is_pinned,
                'pin_label' => $updated->pin_label,
                'retention_tier' => $updated->retention_tier,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Generate an expiring 5-24 hour CA email download link for a verified encrypted backup.
     */
    public function share(ShareBackupCaRequest $request, string $uuid): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository,
            'can_manage_backups'
        );

        $snapshot = $this->findCompanySnapshot($company?->id ?? 0, $uuid);

        $validated = $request->validated();

        $ttlHours = (int) ($validated['ttl_hours'] ?? 24);

        try {
            $share = $this->backupService->createCaShareLink(
                $snapshot,
                (string) $validated['recipient_email'],
                $ttlHours,
                (int) auth()->guard('admin')->id(),
                TallyLocale::normalize((string) ($validated['locale'] ?? TallyLocale::code()))
            );
        } catch (BackupException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                ], $exception->statusCode);
            }

            return back()->with('error', $exception->getMessage());
        }

        $message = tally_t('tally_sync::app.backups.ca-shared', ['hours' => $ttlHours]);

        if ($request->hasSession()) {
            $request->session()->put('tally_latest_ca_share', $share);
        }

        if ($request->expectsJson()) {
            return response()->json(array_merge($share, ['message' => $message]), 201);
        }

        return back()->with('success', $message);
    }

    /**
     * Stream a verified encrypted .otbak cloud backup archive directly to the authenticated admin.
     */
    public function download(Request $request, string $uuid): StreamedResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $snapshot = $this->findCompanySnapshot($company?->id ?? 0, $uuid);

        try {
            return $this->backupService->streamDownload($snapshot->backup_uuid);
        } catch (BackupException $exception) {
            abort($exception->statusCode, $exception->getMessage());
        }
    }

    /**
     * Download a printable Emergency Recovery Card PDF with restore instructions and QR code.
     */
    public function recoveryCard(Request $request): Response
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        if (! $company) {
            abort(404, 'No active Tally company found.');
        }

        $latest = $this->snapshotRepository->getModel()
            ->newQuery()
            ->where('tally_company_id', $company->id)
            ->orderByDesc('id')
            ->first();

        $fingerprint = (string) ($latest?->key_fingerprint ?? 'UNSET-FINGERPRINT');

        $placeholderKey = 'PRINT-LOCAL-RECOVERY-KEY-FROM-127.0.0.1:19450';

        $locale = TallyLocale::normalize((string) $request->input('locale', TallyLocale::code()));

        $bytes = $this->pdfRendererService->renderRecoveryCardPdf($company, $placeholderKey, $fingerprint, $locale);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="emergency-recovery-card-'.$company->company_number.'.pdf"',
        ]);
    }

    /**
     * Find a backup snapshot scoped strictly to the active company by UUID or abort 404.
     */
    protected function findCompanySnapshot(int $companyId, string $uuid): TallyBackupSnapshot
    {
        $snapshot = $this->snapshotRepository->getModel()
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->where('backup_uuid', strtolower(trim($uuid)))
            ->first();

        if (! $snapshot instanceof TallyBackupSnapshot) {
            abort(404, 'Backup snapshot not found.');
        }

        return $snapshot;
    }
}
