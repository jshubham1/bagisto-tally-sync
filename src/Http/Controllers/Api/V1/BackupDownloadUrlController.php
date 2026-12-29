<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use OpenTally\BagistoTallySync\Exceptions\BackupException;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Services\BackupService;
use Symfony\Component\HttpFoundation\Response;

class BackupDownloadUrlController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected BackupService $backupService,
    ) {}

    /**
     * Issue a short-lived signed or presigned download URL for a verified backup snapshot.
     */
    public function show(Request $request, string $uuid): JsonResponse
    {
        $agent = $request->attributes->get('tally_agent');

        if (! $agent instanceof TallyAgent) {
            return response()->json([
                'error' => 'unauthenticated',
                'message' => trans('tally_sync::app.api.unauthenticated'),
            ], 401);
        }

        try {
            $result = $this->backupService->issueDownloadUrl($agent, $uuid, 5);
        } catch (BackupException $exception) {
            return response()->json([
                'error' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], $exception->statusCode);
        }

        return response()->json($result, 200);
    }

    /**
     * Stream a verified backup archive over a temporary signed download URL.
     */
    public function download(string $uuid): Response
    {
        try {
            return $this->backupService->streamDownload($uuid);
        } catch (BackupException $exception) {
            return response()->json([
                'error' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], $exception->statusCode);
        }
    }
}
