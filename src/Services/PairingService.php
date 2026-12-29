<?php

namespace OpenTally\BagistoTallySync\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Exceptions\PairingException;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyPairingCode;
use OpenTally\BagistoTallySync\Repositories\TallyAgentRepository;
use OpenTally\BagistoTallySync\Repositories\TallyPairingCodeRepository;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class PairingService
{
    /**
     * Unambiguous Crockford Base32 character set used for one-time pairing codes.
     *
     * @var string
     */
    public const CROCKFORD_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /**
     * Create a new service instance.
     */
    public function __construct(
        protected TallyPairingCodeRepository $pairingCodeRepository,
        protected TallyAgentRepository $agentRepository,
    ) {}

    /**
     * Generate and persist a new one-time XXXX-XXXX Crockford Base32 pairing code.
     *
     * @return array{code: string, pairing_code: TallyPairingCode, expires_at: string}
     */
    public function generateCode(?int $adminId = null, ?string $agentLabel = null): array
    {
        $alphabetLength = strlen(self::CROCKFORD_ALPHABET);

        $raw = '';

        for ($index = 0; $index < 8; $index++) {
            $raw .= self::CROCKFORD_ALPHABET[random_int(0, $alphabetLength - 1)];
        }

        $formatted = substr($raw, 0, 4).'-'.substr($raw, 4, 4);

        $ttlMinutes = (int) config('tally-sync.pairing.ttl_minutes', 10);

        $expiresAt = now()->addMinutes($ttlMinutes);

        /** @var TallyPairingCode $record */
        $record = $this->pairingCodeRepository->create([
            'code_hash' => hash('sha256', $raw),
            'agent_label' => InputNormalizer::nullableString($agentLabel, 120),
            'created_by_admin_id' => $adminId,
            'expires_at' => $expiresAt,
        ]);

        return [
            'code' => $formatted,
            'pairing_code' => $record,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /**
     * Normalize a user-entered pairing code to uppercase 8-character Crockford Base32.
     */
    public function normalizeCode(string $rawCode): string
    {
        $cleaned = strtoupper(str_replace(['-', ' ', "\t", "\n", "\r"], '', $rawCode));

        $cleaned = strtr($cleaned, [
            'I' => '1',
            'L' => '1',
            'O' => '0',
        ]);

        return $cleaned;
    }

    /**
     * Exchange a one-time pairing code for per-device bearer and HMAC credentials.
     *
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    public function redeemCode(string $rawCode, array $metadata, string $clientIp): array
    {
        if (Cache::has($this->ipBanCacheKey($clientIp))) {
            throw new PairingException(
                'pairing_ip_banned',
                trans('tally_sync::app.api.pairing-rate-limited'),
                429
            );
        }

        $normalized = $this->normalizeCode($rawCode);

        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{8}$/', $normalized) !== 1) {
            $this->handleFailedAttempt($clientIp);
        }

        $codeHash = hash('sha256', $normalized);

        $record = $this->pairingCodeRepository->findActiveByHash($codeHash);

        if (
            ! $record
            || ! hash_equals((string) $record->code_hash, $codeHash)
        ) {
            $this->handleFailedAttempt($clientIp);
        }

        $deviceToken = bin2hex(random_bytes(32));

        $hmacSecret = bin2hex(random_bytes(32));

        $agentName = InputNormalizer::nullableString($metadata['name'] ?? null, 120)
            ?? $record->agent_label
            ?? InputNormalizer::nullableString($metadata['machine_name'] ?? null, 120)
            ?? 'OpenTally Bridge';

        $machineName = InputNormalizer::nullableString($metadata['machine_name'] ?? null, 120) ?? 'unknown-host';

        $osVersion = InputNormalizer::nullableString($metadata['os_version'] ?? null, 80) ?? 'unknown-os';

        $agentVersion = InputNormalizer::nullableString($metadata['agent_version'] ?? null, 32) ?? '0.0.0';

        /** @var TallyAgent $agent */
        $agent = DB::transaction(function () use (
            $record,
            $deviceToken,
            $hmacSecret,
            $agentName,
            $machineName,
            $osVersion,
            $agentVersion,
            $clientIp
        ): TallyAgent {
            $now = now();

            /** @var TallyAgent $createdAgent */
            $createdAgent = $this->agentRepository->create([
                'name' => $agentName,
                'machine_name' => $machineName,
                'os_version' => $osVersion,
                'agent_version' => $agentVersion,
                'token_hash' => hash('sha256', $deviceToken),
                'hmac_secret_encrypted' => Crypt::encryptString($hmacSecret),
                'status' => 'online',
                'last_heartbeat_at' => $now,
                'last_ip' => $clientIp,
                'created_by_admin_id' => $record->created_by_admin_id,
            ]);

            $updated = DB::table('tally_pairing_codes')
                ->where('id', $record->id)
                ->whereNull('consumed_at')
                ->whereNull('revoked_at')
                ->where('expires_at', '>', $now)
                ->update([
                    'consumed_at' => $now,
                    'consumed_by_agent_id' => $createdAgent->id,
                    'updated_at' => $now,
                ]);

            if ($updated !== 1) {
                throw new PairingException(
                    'pairing_code_already_used',
                    trans('tally_sync::app.api.invalid-pairing-code'),
                    401
                );
            }

            return $createdAgent;
        });

        Cache::forget($this->ipFailCacheKey($clientIp));

        return [
            'agent_id' => $agent->id,
            'device_token' => $deviceToken,
            'hmac_secret' => $hmacSecret,
            'config' => [
                'heartbeat_interval_seconds' => (int) config('tally-sync.security.heartbeat_interval_seconds', 30),
                'max_batch_rows' => (int) config('tally-sync.security.max_batch_rows', 500),
                'max_wire_bytes' => (int) config('tally-sync.security.max_wire_bytes', 2097152),
                'backup_chunk_bytes' => (int) config('tally-sync.security.default_backup_chunk_bytes', 8388608),
            ],
        ];
    }

    /**
     * Record a failed pairing attempt and trigger IP ban or global code revocation when thresholds hit.
     */
    protected function handleFailedAttempt(string $clientIp): never
    {
        $ipMaxFailures = (int) config('tally-sync.pairing.ip_max_failures', 5);

        $ipBanSeconds = (int) config('tally-sync.pairing.ip_ban_minutes', 15) * 60;

        $globalMaxFailures = (int) config('tally-sync.pairing.global_max_failures', 10);

        $globalWindowSeconds = (int) config('tally-sync.pairing.global_window_minutes', 15) * 60;

        $ipFailKey = $this->ipFailCacheKey($clientIp);

        $ipFailures = $this->incrementWindowCounter($ipFailKey, $ipBanSeconds);

        $globalFailures = $this->incrementWindowCounter($this->globalFailCacheKey(), $globalWindowSeconds);

        if ($globalFailures >= $globalMaxFailures) {
            $this->pairingCodeRepository->revokeAllActive();
        }

        if ($ipFailures >= $ipMaxFailures) {
            Cache::put($this->ipBanCacheKey($clientIp), 1, $ipBanSeconds);

            throw new PairingException(
                'pairing_ip_banned',
                trans('tally_sync::app.api.pairing-rate-limited'),
                429
            );
        }

        throw new PairingException(
            'invalid_pairing_code',
            trans('tally_sync::app.api.invalid-pairing-code'),
            401
        );
    }

    /**
     * Increment a time-windowed cache failure counter safely across array and Redis stores.
     */
    protected function incrementWindowCounter(string $key, int $ttlSeconds): int
    {
        if (Cache::add($key, 1, $ttlSeconds)) {
            return 1;
        }

        return (int) Cache::increment($key);
    }

    /**
     * Return the cache key tracking failed pairing attempts for an IP address.
     */
    protected function ipFailCacheKey(string $clientIp): string
    {
        return "tally:pair:ip_fail:{$clientIp}";
    }

    /**
     * Return the cache key marking an IP address as temporarily banned from pairing.
     */
    protected function ipBanCacheKey(string $clientIp): string
    {
        return "tally:pair:ip_ban:{$clientIp}";
    }

    /**
     * Return the cache key tracking global failed pairing attempts across all IPs.
     */
    protected function globalFailCacheKey(): string
    {
        return 'tally:pair:global_fail';
    }
}
