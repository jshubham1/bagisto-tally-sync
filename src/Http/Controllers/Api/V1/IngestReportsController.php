<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use OpenTally\BagistoTallySync\Exceptions\IngestException;
use OpenTally\BagistoTallySync\Http\Requests\IngestReportsRequest;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Services\ReportSnapshotService;

class IngestReportsController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected ReportSnapshotService $reportSnapshotService,
    ) {}

    /**
     * Synchronously ingest allowlisted authoritative Tally report snapshots.
     */
    public function store(IngestReportsRequest $request): JsonResponse
    {
        /** @var TallyAgent $agent */
        $agent = $request->attributes->get('tally_agent');

        $idempotencyKey = (string) $request->attributes->get('tally_idempotency_key', trim((string) $request->header('X-Idempotency-Key', '')));

        $payloadHash = (string) $request->attributes->get('tally_inflated_payload_sha256', hash('sha256', (string) $request->getContent()));

        try {
            $result = $this->reportSnapshotService->ingest(
                $agent,
                (int) $request->input('tally_company_id'),
                $idempotencyKey,
                $payloadHash,
                $request->all(),
            );

            return response()->json($result, 200);
        } catch (IngestException $exception) {
            return response()->json([
                'error' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], $exception->statusCode);
        }
    }
}
