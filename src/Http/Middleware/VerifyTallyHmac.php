<?php

namespace OpenTally\BagistoTallySync\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use Symfony\Component\HttpFoundation\Response;

class VerifyTallyHmac
{
    /**
     * Verify HMAC-SHA256 signatures, clock skew, and Redis nonce uniqueness prior to decompression.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $agent = $request->attributes->get('tally_agent');

        $hmacSecret = $request->attributes->get('tally_agent_hmac_secret');

        if (
            ! $agent instanceof TallyAgent
            || ! is_string($hmacSecret)
            || $hmacSecret === ''
        ) {
            return $this->errorResponse('unauthenticated', trans('tally_sync::app.api.unauthenticated'), 401);
        }

        $timestampHeader = trim((string) $request->header('X-Tally-Timestamp', ''));

        $nonceHeader = trim((string) $request->header('X-Tally-Nonce', ''));

        $signatureHeader = strtolower(trim((string) $request->header('X-Tally-Signature', '')));

        $idempotencyKey = trim((string) $request->header('X-Idempotency-Key', ''));

        if (
            $timestampHeader === ''
            || ! ctype_digit($timestampHeader)
            || $nonceHeader === ''
            || strlen($nonceHeader) > 128
            || ! preg_match('/^[a-f0-9]{64}$/', $signatureHeader)
        ) {
            return $this->errorResponse('invalid_signature', trans('tally_sync::app.api.invalid-signature'), 401);
        }

        $maxSkew = (int) config('tally-sync.security.clock_skew_seconds', 300);

        if (abs(time() - (int) $timestampHeader) > $maxSkew) {
            return $this->errorResponse('clock_skew_exceeded', trans('tally_sync::app.api.clock-skew'), 401);
        }

        $bodySha256 = $this->resolveBodySha256($request);

        if ($bodySha256 instanceof JsonResponse) {
            return $bodySha256;
        }

        $canonical = implode("\n", [
            strtoupper($request->getMethod()),
            $request->getPathInfo(),
            $timestampHeader,
            $nonceHeader,
            $idempotencyKey,
            $bodySha256,
        ]);

        $expectedSignature = hash_hmac('sha256', $canonical, $hmacSecret);

        if (! hash_equals($expectedSignature, $signatureHeader)) {
            return $this->errorResponse('invalid_signature', trans('tally_sync::app.api.invalid-signature'), 401);
        }

        $nonceTtl = (int) config('tally-sync.security.nonce_ttl_seconds', 600);

        $nonceKey = "tally:nonce:{$agent->id}:{$nonceHeader}";

        if (! Cache::add($nonceKey, 1, $nonceTtl)) {
            return $this->errorResponse('nonce_replayed', trans('tally_sync::app.api.nonce-replayed'), 401);
        }

        $request->attributes->set('tally_body_sha256', $bodySha256);

        $request->attributes->set('tally_idempotency_key', $idempotencyKey);

        return $next($request);
    }

    /**
     * Resolve the SHA-256 digest of the wire body without buffering binary backup chunk uploads.
     */
    protected function resolveBodySha256(Request $request): string|JsonResponse
    {
        if ($this->isBinaryChunkUpload($request)) {
            $chunkSha256 = strtolower(trim((string) $request->header('X-Chunk-Sha256', '')));

            if (! preg_match('/^[a-f0-9]{64}$/', $chunkSha256)) {
                return $this->errorResponse('invalid_chunk_sha256', trans('tally_sync::app.api.invalid-signature'), 422);
            }

            return $chunkSha256;
        }

        $rawBody = (string) $request->getContent();

        $maxWireBytes = (int) config('tally-sync.security.max_wire_bytes', 2097152);

        if (strlen($rawBody) > $maxWireBytes) {
            return $this->errorResponse('payload_too_large', trans('tally_sync::app.api.payload-too-large'), 413);
        }

        return hash('sha256', $rawBody);
    }

    /**
     * Determine whether the current request targets the streaming binary backup chunk PUT route.
     */
    protected function isBinaryChunkUpload(Request $request): bool
    {
        if ($request->routeIs('tally_sync.api.backups.chunks.upload')) {
            return true;
        }

        return strtoupper($request->getMethod()) === 'PUT'
            && preg_match('#^/api/tally-sync/v1/backups/[^/]+/chunks/\d+$#', $request->getPathInfo()) === 1;
    }

    /**
     * Build a structured JSON security rejection response.
     */
    protected function errorResponse(string $code, string $message, int $status): JsonResponse
    {
        return response()->json([
            'error' => $code,
            'message' => $message,
        ], $status);
    }
}
