<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Http\Requests\HeartbeatRequest;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Repositories\TallyAgentRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;

class HeartbeatController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyAgentRepository $agentRepository,
        protected TallyCompanyRepository $companyRepository,
    ) {}

    /**
     * Record connector health telemetry and return linked company cursors and wake hints.
     */
    public function store(HeartbeatRequest $request): JsonResponse
    {
        /** @var TallyAgent $agent */
        $agent = $request->attributes->get('tally_agent');

        $validated = $request->validated();

        $update = [
            'status' => 'online',
            'last_heartbeat_at' => now(),
            'last_ip' => $request->ip(),
        ];

        foreach (['machine_name', 'os_version', 'agent_version', 'tally_app_name', 'tally_version', 'tally_edition'] as $field) {
            if (
                array_key_exists($field, $validated)
                && $validated[$field] !== null
            ) {
                $update[$field] = $validated[$field];
            }
        }

        if (array_key_exists('is_educational_mode', $validated)) {
            $update['is_educational_mode'] = (bool) $validated['is_educational_mode'];
        }

        if (array_key_exists('diagnostics', $validated)) {
            $update['diagnostics_json'] = $validated['diagnostics'];
        }

        /** @var TallyAgent $freshAgent */
        $freshAgent = $this->agentRepository->update($update, $agent->id);

        $companies = $this->companyRepository->listForAgent((int) $freshAgent->id);

        $companyIds = $companies->pluck('id')->all();

        $outboxCompanyIds = $companyIds === []
            ? []
            : DB::table('tally_outbox_jobs')
                ->whereIn('tally_company_id', $companyIds)
                ->whereIn('status', ['pending', 'verifying'])
                ->distinct()
                ->pluck('tally_company_id')
                ->map(fn ($id) => (int) $id)
                ->all();

        $hasPendingOutbox = $outboxCompanyIds !== [];

        $backupRequested = false;

        $reportRefreshRequested = false;

        $companySummaries = [];

        foreach ($companies as $company) {
            /** @var TallyCompany $company */
            $companyBackupRequested = $company->backup_requested_at !== null;

            $companyReportRefresh = $company->report_refresh_requested_at !== null;

            $companyHasOutbox = in_array((int) $company->id, $outboxCompanyIds, true);

            $backupRequested = $backupRequested || $companyBackupRequested;

            $reportRefreshRequested = $reportRefreshRequested || $companyReportRefresh;

            $companySummaries[] = [
                'tally_company_id' => (int) $company->id,
                'identity_hash' => $company->identity_hash,
                'company_guid' => $company->company_guid,
                'company_number' => $company->company_number,
                'name' => $company->name,
                'sync_enabled' => (bool) $company->sync_enabled,
                'is_sandbox' => (bool) $company->is_sandbox,
                'last_master_alter_id' => (int) $company->last_master_alter_id,
                'last_voucher_alter_id' => (int) $company->last_voucher_alter_id,
                'min_writable_date' => $company->min_writable_date?->format('Y-m-d'),
                'backup_requested' => $companyBackupRequested,
                'report_refresh_requested' => $companyReportRefresh,
                'has_pending_outbox' => $companyHasOutbox,
            ];
        }

        return response()->json([
            'server_time' => now()->toIso8601String(),
            'agent_id' => (int) $freshAgent->id,
            'force_sync' => $freshAgent->force_sync_requested_at !== null,
            'rotate_credentials' => $freshAgent->rotation_requested_at !== null,
            'has_pending_outbox' => $hasPendingOutbox,
            'backup_requested' => $backupRequested,
            'report_refresh_requested' => $reportRefreshRequested,
            'companies' => $companySummaries,
        ], 200);
    }
}
