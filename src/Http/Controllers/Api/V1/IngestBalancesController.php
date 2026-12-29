<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use OpenTally\BagistoTallySync\Exceptions\IngestException;
use OpenTally\BagistoTallySync\Http\Requests\IngestBalancesRequest;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Services\BalancesIngestService;

class IngestBalancesController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected BalancesIngestService $balancesIngestService,
    ) {}

    /**
     * Synchronously ingest stock balances, ledger balances, and chunked outstanding bills.
     */
    public function store(IngestBalancesRequest $request): JsonResponse
    {
        /** @var TallyAgent $agent */
        $agent = $request->attributes->get('tally_agent');

        $idempotencyKey = (string) $request->attributes->get('tally_idempotency_key', trim((string) $request->header('X-Idempotency-Key', '')));

        $payloadHash = (string) $request->attributes->get('tally_inflated_payload_sha256', hash('sha256', (string) $request->getContent()));

        try {
            $result = $this->balancesIngestService->ingest(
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
