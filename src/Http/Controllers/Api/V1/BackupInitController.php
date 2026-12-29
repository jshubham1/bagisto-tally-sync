<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use OpenTally\BagistoTallySync\Exceptions\BackupException;
use OpenTally\BagistoTallySync\Http\Requests\BackupInitRequest;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Services\BackupService;

class BackupInitController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected BackupService $backupService,
    ) {}

    /**
     * Initialize or resume a cloud backup upload session.
     */
    public function store(BackupInitRequest $request): JsonResponse
    {
        $agent = $request->attributes->get('tally_agent');

        if (! $agent instanceof TallyAgent) {
            return response()->json([
                'error' => 'unauthenticated',
                'message' => trans('tally_sync::app.api.unauthenticated'),
            ], 401);
        }

        try {
            $result = $this->backupService->initBackup($agent, $request->validated());
        } catch (BackupException $exception) {
            return response()->json([
                'error' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], $exception->statusCode);
        }

        return response()->json($result, 200);
    }
}
