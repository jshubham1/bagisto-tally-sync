<?php

namespace OpenTally\BagistoTallySync\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Repositories\TallyAgentRepository;

class TokenRotationService
{
    /**
     * Create a new service instance.
     */
    public function __construct(
        protected TallyAgentRepository $agentRepository,
    ) {}

    /**
     * Signal an agent to rotate its bearer and HMAC credentials on its next heartbeat.
     */
    public function requestRotation(TallyAgent $agent): TallyAgent
    {
        /** @var TallyAgent $updated */
        $updated = $this->agentRepository->update([
            'rotation_requested_at' => now(),
        ], $agent->id);

        return $updated;
    }

    /**
     * Rotate an agent's active credentials while keeping previous keys valid for a short grace window.
     *
     * @return array{agent_id: int, device_token: string, hmac_secret: string, previous_credentials_expires_at: string}
     */
    public function rotate(TallyAgent $agent): array
    {
        $newToken = bin2hex(random_bytes(32));

        $newSecret = bin2hex(random_bytes(32));

        $graceMinutes = (int) config('tally-sync.security.token_rotation_grace_minutes', 5);

        $graceExpiresAt = now()->addMinutes($graceMinutes);

        DB::transaction(function () use ($agent, $newToken, $newSecret, $graceExpiresAt): void {
            $fresh = $this->agentRepository->findOrFail($agent->id);

            $this->agentRepository->update([
                'previous_token_hash' => $fresh->token_hash,
                'previous_hmac_secret_encrypted' => $fresh->hmac_secret_encrypted,
                'previous_credentials_expires_at' => $graceExpiresAt,
                'token_hash' => hash('sha256', $newToken),
                'hmac_secret_encrypted' => Crypt::encryptString($newSecret),
                'rotation_requested_at' => null,
            ], $fresh->id);
        });

        return [
            'agent_id' => (int) $agent->id,
            'device_token' => $newToken,
            'hmac_secret' => $newSecret,
            'previous_credentials_expires_at' => $graceExpiresAt->toIso8601String(),
        ];
    }

    /**
     * Immediately revoke both active and grace-window credentials for an agent.
     */
    public function revoke(TallyAgent $agent): TallyAgent
    {
        /** @var TallyAgent $updated */
        $updated = $this->agentRepository->update([
            'status' => 'revoked',
            'revoked_at' => now(),
            'previous_token_hash' => null,
            'previous_hmac_secret_encrypted' => null,
            'previous_credentials_expires_at' => null,
            'rotation_requested_at' => null,
        ], $agent->id);

        return $updated;
    }
}
