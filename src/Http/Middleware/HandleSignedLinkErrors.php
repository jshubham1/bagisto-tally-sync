<?php

namespace OpenTally\BagistoTallySync\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Symfony\Component\HttpFoundation\Response;

class HandleSignedLinkErrors
{
    /**
     * Validate signed API links cleanly and return a stateless 403 without invoking storefront error views.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasValidSignature()) {
            return $this->invalidSignatureResponse($request);
        }

        try {
            return $next($request);
        } catch (InvalidSignatureException) {
            return $this->invalidSignatureResponse($request);
        }
    }

    /**
     * Build a stateless 403 JSON or plain-text response for invalid or expired signed links.
     */
    protected function invalidSignatureResponse(Request $request): Response
    {
        if ($request->expectsJson()) {
            return response()->json([
                'error' => 'invalid_signature',
                'message' => 'This signed link is invalid or has expired.',
            ], 403);
        }

        return response('This signed link is invalid or has expired.', 403, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }
}
