<?php

namespace OpenTally\BagistoTallySync\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use OpenTally\BagistoTallySync\Exceptions\BackupException;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Services\BackupService;

class BackupChunkController extends Controller
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected BackupService $backupService,
    ) {}

    /**
     * Stream and verify a single binary relay backup chunk without buffering the body in RAM.
     */
    public function store(Request $request, string $uuid, int $index): JsonResponse
    {
        $agent = $request->attributes->get('tally_agent');

        if (! $agent instanceof TallyAgent) {
            return response()->json([
                'error' => 'unauthenticated',
                'message' => trans('tally_sync::app.api.unauthenticated'),
            ], 401);
        }

        $expectedSha256 = strtolower(trim((string) $request->header('X-Chunk-Sha256', '')));

        if (! preg_match('/^[a-f0-9]{64}$/', $expectedSha256)) {
            return response()->json([
                'error' => 'invalid_chunk_sha256',
                'message' => 'A valid 64-character hex X-Chunk-Sha256 header is required.',
            ], 422);
        }

        $stream = $request->getContent(true);

        try {
            $result = $this->backupService->uploadChunk(
                $agent,
                $uuid,
                $index,
                $expectedSha256,
                $stream,
            );
        } catch (BackupException $exception) {
            return response()->json([
                'error' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], $exception->statusCode);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return response()->json($result, 200);
    }
}
