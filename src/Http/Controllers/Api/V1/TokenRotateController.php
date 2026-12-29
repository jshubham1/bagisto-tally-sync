<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Services\TokenRotationService;

class TokenRotateController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected TokenRotationService $rotationService,
    ) {}

    /**
     * Rotate active connector credentials and preserve prior credentials for the grace window.
     */
    public function store(Request $request): JsonResponse
    {
        /** @var TallyAgent $agent */
        $agent = $request->attributes->get('tally_agent');

        $rotated = $this->rotationService->rotate($agent);

        return response()->json($rotated, 200);
    }
}
