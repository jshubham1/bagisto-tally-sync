<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use OpenTally\BagistoTallySync\Exceptions\OutboxValidationException;
use OpenTally\BagistoTallySync\Http\Requests\OutboxAckRequest;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Services\OutboxWriteService;

class OutboxAckController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected OutboxWriteService $outboxWriteService,
    ) {}

    /**
     * Record the final agent execution verdict and immutable encrypted XML audit log.
     */
    public function store(OutboxAckRequest $request, int $jobId): JsonResponse
    {
        $agent = $request->attributes->get('tally_agent');

        if (! $agent instanceof TallyAgent) {
            return response()->json([
                'error' => 'unauthenticated',
                'message' => trans('tally_sync::app.api.unauthenticated'),
            ], 401);
        }

        try {
            $result = $this->outboxWriteService->acknowledgeJob(
                $agent,
                $jobId,
                $request->validated(),
                $request->ip(),
            );
        } catch (OutboxValidationException $exception) {
            return response()->json([
                'error' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], $exception->statusCode);
        }

        return response()->json($result, 200);
    }
}
