<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use OpenTally\BagistoTallySync\Exceptions\BackupException;
use OpenTally\BagistoTallySync\Http\Requests\BackupCompleteRequest;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Services\BackupService;

class BackupCompleteController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected BackupService $backupService,
    ) {}

    /**
     * Finalize and SHA-256 verify a completed encrypted cloud backup archive.
     */
    public function store(BackupCompleteRequest $request, string $uuid): JsonResponse
    {
        $agent = $request->attributes->get('tally_agent');

        if (! $agent instanceof TallyAgent) {
            return response()->json([
                'error' => 'unauthenticated',
                'message' => trans('tally_sync::app.api.unauthenticated'),
            ], 401);
        }

        try {
            $result = $this->backupService->completeBackup($agent, $uuid, $request->validated());
        } catch (BackupException $exception) {
            return response()->json([
                'error' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], $exception->statusCode);
        }

        return response()->json($result, 200);
    }
}
