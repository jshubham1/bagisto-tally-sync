<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use OpenTally\BagistoTallySync\Exceptions\OutboxValidationException;
use OpenTally\BagistoTallySync\Http\Requests\OutboxLeaseRequest;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Services\OutboxWriteService;

class OutboxLeaseController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected OutboxWriteService $outboxWriteService,
    ) {}

    /**
     * Atomically recover expired leases into verifying and lease eligible outbox jobs.
     */
    public function store(OutboxLeaseRequest $request): JsonResponse
    {
        $agent = $request->attributes->get('tally_agent');

        if (! $agent instanceof TallyAgent) {
            return response()->json([
                'error' => 'unauthenticated',
                'message' => trans('tally_sync::app.api.unauthenticated'),
            ], 401);
        }

        $validated = $request->validated();

        try {
            $jobs = $this->outboxWriteService->leaseJobs(
                $agent,
                isset($validated['tally_company_id']) ? (int) $validated['tally_company_id'] : null,
                isset($validated['limit']) ? (int) $validated['limit'] : 10,
            );
        } catch (OutboxValidationException $exception) {
            return response()->json([
                'error' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], $exception->statusCode);
        }

        return response()->json([
            'jobs' => $jobs,
        ], 200);
    }
}
