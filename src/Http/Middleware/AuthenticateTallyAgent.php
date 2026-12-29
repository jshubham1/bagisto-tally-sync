<?php

namespace OpenTally\BagistoTallySync\Http\Middleware;

use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use OpenTally\BagistoTallySync\Repositories\TallyAgentRepository;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateTallyAgent
{
    /**
     * Create a new middleware instance.
     */
    public function __construct(
        protected TallyAgentRepository $agentRepository,
    ) {}

    /**
     * Authenticate an incoming connector request using active or grace-window SHA-256 bearer tokens.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $bearerToken = $request->bearerToken();

        if (
            ! is_string($bearerToken)
            || trim($bearerToken) === ''
        ) {
            return $this->unauthorized();
        }

        $tokenHash = hash('sha256', $bearerToken);

        $usedPrevious = false;

        $agent = $this->agentRepository->findByTokenHash($tokenHash);

        if (! $agent) {
            $agent = $this->agentRepository->findByPreviousTokenHash($tokenHash);

            $usedPrevious = $agent !== null;
        }

        if (
            ! $agent
            || $agent->status === 'revoked'
            || $agent->revoked_at !== null
        ) {
            return $this->unauthorized();
        }

        $encryptedSecret = $usedPrevious
            ? $agent->previous_hmac_secret_encrypted
            : $agent->hmac_secret_encrypted;

        if (
            ! is_string($encryptedSecret)
            || $encryptedSecret === ''
        ) {
            return $this->unauthorized();
        }

        try {
            $hmacSecret = Crypt::decryptString($encryptedSecret);
        } catch (DecryptException) {
            return $this->unauthorized();
        }

        $request->attributes->set('tally_agent', $agent);

        $request->attributes->set('tally_agent_hmac_secret', $hmacSecret);

        $request->attributes->set('tally_agent_using_previous_credential', $usedPrevious);

        return $next($request);
    }

    /**
     * Return a consistent JSON unauthorized error response.
     */
    protected function unauthorized(): JsonResponse
    {
        return response()->json([
            'error' => 'unauthenticated',
            'message' => trans('tally_sync::app.api.unauthenticated'),
        ], 401);
    }
}
