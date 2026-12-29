<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\View\View;
use OpenTally\BagistoTallySync\DataGrids\AuditLogDataGrid;
use OpenTally\BagistoTallySync\Models\TallyWriteAuditLog;
use OpenTally\BagistoTallySync\Repositories\TallyAdminPreferenceRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyWriteAuditLogRepository;

class AuditLogController extends TallyAdminController
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $accessRepository,
        protected TallyAdminPreferenceRepository $preferenceRepository,
        protected TallyWriteAuditLogRepository $auditLogRepository,
    ) {}

    /**
     * Display the immutable write audit log inspector or serve AuditLogDataGrid AJAX rows.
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
            return datagrid(AuditLogDataGrid::class)->process();
        }

        $accessible = $this->accessibleCompanies($this->companyRepository, $this->accessRepository);

        $chrome = $this->buildChromeContext($request, $company, $accessible, 'backups');

        $recentLogs = $company
            ? $this->auditLogRepository->getModel()->newQuery()
                ->where('tally_company_id', $company->id)
                ->orderByDesc('id')
                ->limit(30)
                ->get([
                    'id',
                    'action_type',
                    'posting_mode',
                    'remote_id',
                    'tally_guid',
                    'request_sha256',
                    'counters_json',
                    'readback_verdict',
                    'error_code',
                    'error_message',
                    'duration_ms',
                    'created_at',
                ])
            : collect();

        return view('tally_sync::admin.audit-logs.index', array_merge($chrome, [
            'recentLogs' => $recentLogs,
        ]));
    }

    /**
     * Decrypt and return raw request and response XML payloads for an audit log (Super Admin only).
     */
    public function decryptXml(Request $request, int $id): JsonResponse
    {
        $this->requireSuperAdmin();

        $company = $this->resolveAuthorizedCompany(
            $request,
            $this->companyRepository,
            $this->accessRepository,
            $this->preferenceRepository
        );

        $log = $this->auditLogRepository->getModel()
            ->newQuery()
            ->where('tally_company_id', $company?->id ?? 0)
            ->where('id', $id)
            ->first();

        if (! $log instanceof TallyWriteAuditLog) {
            abort(404, 'Write audit log not found.');
        }

        return response()->json([
            'id' => (int) $log->id,
            'remote_id' => $log->remote_id,
            'action_type' => $log->action_type,
            'posting_mode' => $log->posting_mode,
            'readback_verdict' => $log->readback_verdict,
            'counters' => $log->counters_json,
            'request_sha256' => $log->request_sha256,
            'request_xml' => Crypt::decryptString((string) $log->request_xml_encrypted),
            'response_xml' => $log->response_xml_encrypted !== null
                ? Crypt::decryptString((string) $log->response_xml_encrypted)
                : null,
        ]);
    }
}
