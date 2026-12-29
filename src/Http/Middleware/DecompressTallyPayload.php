<?php

namespace OpenTally\BagistoTallySync\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JsonException;
use Symfony\Component\HttpFoundation\Response;

class DecompressTallyPayload
{
    /**
     * Compressed slice size fed into inflate_add per iteration to bound memory spikes.
     *
     * @var int
     */
    protected const COMPRESSED_SLICE_BYTES = 1024;

    /**
     * Inflate gzip-encoded JSON payloads using streaming ext-zlib with a hard memory cap.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $encoding = strtolower(trim((string) $request->header('Content-Encoding', '')));

        if ($encoding !== 'gzip') {
            $request->attributes->set('tally_inflated_payload_sha256', hash('sha256', (string) $request->getContent()));

            return $next($request);
        }

        $compressed = (string) $request->getContent();

        $maxWireBytes = (int) config('tally-sync.security.max_wire_bytes', 2097152);

        if (strlen($compressed) > $maxWireBytes) {
            return $this->errorResponse('payload_too_large', trans('tally_sync::app.api.payload-too-large'), 413);
        }

        $inflated = $this->inflateBounded($compressed);

        if ($inflated instanceof JsonResponse) {
            return $inflated;
        }

        try {
            $decoded = json_decode($inflated, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->errorResponse('invalid_json', trans('tally_sync::app.api.invalid-gzip'), 400);
        }

        if (! is_array($decoded)) {
            return $this->errorResponse('invalid_json', trans('tally_sync::app.api.invalid-gzip'), 400);
        }

        $request->json()->replace($decoded);

        $request->merge($decoded);

        $request->attributes->set('tally_inflated_payload_sha256', hash('sha256', $inflated));

        return $next($request);
    }

    /**
     * Stream-inflate gzip bytes while strictly aborting if inflated size exceeds the cap.
     */
    protected function inflateBounded(string $compressed): string|JsonResponse
    {
        $maxInflatedBytes = (int) config('tally-sync.security.max_inflated_bytes', 16777216);

        $context = inflate_init(ZLIB_ENCODING_GZIP);

        if ($context === false) {
            return $this->errorResponse('invalid_gzip', trans('tally_sync::app.api.invalid-gzip'), 400);
        }

        $totalCompressed = strlen($compressed);

        $offset = 0;

        $inflated = '';

        $inflatedLength = 0;

        while ($offset < $totalCompressed) {
            $slice = substr($compressed, $offset, self::COMPRESSED_SLICE_BYTES);

            $offset += strlen($slice);

            $flushMode = $offset >= $totalCompressed ? ZLIB_FINISH : ZLIB_NO_FLUSH;

            $chunk = @inflate_add($context, $slice, $flushMode);

            if ($chunk === false) {
                return $this->errorResponse('invalid_gzip', trans('tally_sync::app.api.invalid-gzip'), 400);
            }

            $inflatedLength += strlen($chunk);

            if ($inflatedLength > $maxInflatedBytes) {
                return $this->errorResponse('payload_too_large', trans('tally_sync::app.api.payload-too-large'), 413);
            }

            $inflated .= $chunk;
        }

        if (
            $totalCompressed === 0
            || inflate_get_status($context) !== ZLIB_STREAM_END
        ) {
            return $this->errorResponse('invalid_gzip', trans('tally_sync::app.api.invalid-gzip'), 400);
        }

        return $inflated;
    }

    /**
     * Build a structured JSON payload error response.
     */
    protected function errorResponse(string $code, string $message, int $status): JsonResponse
    {
        return response()->json([
            'error' => $code,
            'message' => $message,
        ], $status);
    }
}
