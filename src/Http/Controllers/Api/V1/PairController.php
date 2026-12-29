<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use OpenTally\BagistoTallySync\Exceptions\PairingException;
use OpenTally\BagistoTallySync\Http\Requests\PairRequest;
use OpenTally\BagistoTallySync\Services\PairingService;

class PairController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected PairingService $pairingService,
    ) {}

    /**
     * Redeem a one-time pairing code and return per-device API credentials.
     */
    public function store(PairRequest $request): JsonResponse
    {
        try {
            $payload = $this->pairingService->redeemCode(
                (string) $request->input('pairing_code'),
                $request->validated(),
                (string) ($request->ip() ?? '0.0.0.0'),
            );

            return response()->json($payload, 201);
        } catch (PairingException $exception) {
            return response()->json([
                'error' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], $exception->statusCode);
        }
    }
}
