<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\DataGrids\OutboxDataGrid;
use OpenTally\BagistoTallySync\Exceptions\OutboxValidationException;
use OpenTally\BagistoTallySync\Http\Requests\RejectOutboxJobRequest;
use OpenTally\BagistoTallySync\Models\TallyOutboxJob;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyOutboxJobRepository;
use OpenTally\BagistoTallySync\Services\OutboxWriteService;

class ApprovalController extends TallyAdminController
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected TallyOutboxJobRepository $outboxJobRepository,
        protected OutboxWriteService $outboxWriteService,
    ) {}

    /**
     * Display the Maker-Checker pending approvals queue and outbox sync DataGrid.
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
            return datagrid(OutboxDataGrid::class)->process();
        }

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'vouchers');

        $awaitingJobs = $company
            ? $this->outboxJobRepository->getModel()->newQuery()
                ->with('createdBy')
                ->where('tally_company_id', $company->id)
                ->where('status', 'awaiting_approval')
                ->orderBy('id')
                ->limit(50)
                ->get()
            : collect();

        $retryableJobs = $company
            ? $this->outboxJobRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereIn('status', ['failed', 'waiting_dependency', 'dead_letter', 'mismatch'])
                ->orderByDesc('id')
                ->limit(30)
                ->get()
            : collect();

        return view('tally_sync::admin.approvals.index', array_merge($chrome, [
            'awaitingJobs' => $awaitingJobs,
            'retryableJobs' => $retryableJobs,
        ]));
    }

    /**
     * Approve an awaiting-approval outbox job enforcing anti-self-approval for non-owner staff.
     */
    public function approve(Request $request, int $jobId): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository,
            'can_approve_vouchers'
        );

        $job = $this->findCompanyOutboxJob($company?->id ?? 0, $jobId);

        try {
            $updated = $this->outboxWriteService->approve($job, (int) auth()->guard('admin')->id());
        } catch (OutboxValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                ], $exception->statusCode);
            }

            if ($exception->statusCode === 403) {
                abort(403, $exception->getMessage());
            }

            return back()->with('error', $exception->getMessage());
        }

        $message = tally_t('tally_sync::app.vouchers.approve-success');

        if ($request->expectsJson()) {
            return response()->json([
                'job_id' => (int) $updated->id,
                'status' => $updated->status,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Reject an awaiting-approval outbox job with a mandatory audit reason.
     */
    public function reject(RejectOutboxJobRequest $request, int $jobId): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository,
            'can_approve_vouchers'
        );

        $job = $this->findCompanyOutboxJob($company?->id ?? 0, $jobId);

        try {
            $updated = $this->outboxWriteService->reject(
                $job,
                (int) auth()->guard('admin')->id(),
                (string) $request->validated('reason')
            );
        } catch (OutboxValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                ], $exception->statusCode);
            }

            return back()->with('error', $exception->getMessage());
        }

        $message = tally_t('tally_sync::app.vouchers.reject-success');

        if ($request->expectsJson()) {
            return response()->json([
                'job_id' => (int) $updated->id,
                'status' => $updated->status,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Re-queue a failed, waiting-dependency, or dead-letter job safely via verifying status.
     */
    public function retry(Request $request, int $jobId): JsonResponse|RedirectResponse
    {
        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository,
            'can_approve_vouchers'
        );

        $job = $this->findCompanyOutboxJob($company?->id ?? 0, $jobId);

        if (! in_array($job->status, ['failed', 'waiting_dependency', 'dead_letter', 'mismatch'], true)) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => 'invalid_job_state',
                    'message' => 'Only failed or dependency-blocked jobs can be retried.',
                ], 422);
            }

            return back()->with('error', 'Only failed or dependency-blocked jobs can be retried.');
        }

        $nextStatus = (int) $job->attempts > 0 ? 'verifying' : 'pending';

        $updated = $this->outboxJobRepository->update([
            'status' => $nextStatus,
            'attempts' => 0,
            'error_code' => null,
            'error_message' => null,
            'lease_token' => null,
            'leased_by_agent_id' => null,
            'leased_until' => null,
        ], (int) $job->id);

        $message = tally_t('tally_sync::app.vouchers.retry-success');

        if ($request->expectsJson()) {
            return response()->json([
                'job_id' => (int) $updated->id,
                'status' => $updated->status,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Find an outbox job scoped strictly to the active company or abort 404.
     */
    protected function findCompanyOutboxJob(int $companyId, int $jobId): TallyOutboxJob
    {
        $job = $this->outboxJobRepository->getModel()
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->where('id', $jobId)
            ->first();

        if (! $job instanceof TallyOutboxJob) {
            abort(404, 'Tally outbox job not found.');
        }

        return $job;
    }
}
