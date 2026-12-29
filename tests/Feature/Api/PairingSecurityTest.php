<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use OpenTally\BagistoTallySync\Models\TallyPairingCode;
use OpenTally\BagistoTallySync\Services\PairingService;

beforeEach(function () {
    Cache::flush();
    RateLimiter::clear('tally-pair');
});

// ============================================================================
// One-Time Pairing Code Generation And Exchange
// ============================================================================

it('generates crockford base32 pairing codes hashed with sha256 and exchanges once', function () {
    $admin = $this->loginAsAdmin();

    $generated = app(PairingService::class)->generateCode((int) $admin->id, 'Shop Counter PC');

    expect($generated['code'])->toMatch('/^[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/');

    $record = TallyPairingCode::findOrFail($generated['pairing_code']->id);

    $rawCode = str_replace('-', '', $generated['code']);

    expect($record->code_hash)->toBe(hash('sha256', $rawCode))
        ->and($record->consumed_at)->toBeNull();

    $firstResponse = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.11'])
        ->postJson('/api/tally-sync/v1/pair', [
            'pairing_code' => strtolower($rawCode),
            'machine_name' => 'COUNTER-DESKTOP',
            'os_version' => 'Windows 11',
            'agent_version' => '1.0.0',
        ]);

    $firstResponse->assertStatus(201)
        ->assertJsonStructure([
            'agent_id',
            'device_token',
            'hmac_secret',
            'config' => ['heartbeat_interval_seconds', 'max_batch_rows', 'max_wire_bytes', 'backup_chunk_bytes'],
        ]);

    expect(strlen($firstResponse->json('device_token')))->toBe(64)
        ->and(strlen($firstResponse->json('hmac_secret')))->toBe(64);

    $record->refresh();

    expect($record->consumed_at)->not->toBeNull()
        ->and($record->consumed_by_agent_id)->toBe($firstResponse->json('agent_id'));

    $replayResponse = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.12'])
        ->postJson('/api/tally-sync/v1/pair', [
            'pairing_code' => $generated['code'],
            'machine_name' => 'SECOND-PC',
            'os_version' => 'Windows 11',
            'agent_version' => '1.0.0',
        ]);

    $replayResponse->assertStatus(401)
        ->assertJsonPath('error', 'invalid_pairing_code');
});

it('rejects expired pairing codes beyond their 10-minute ttl', function () {
    $generated = app(PairingService::class)->generateCode(null, 'Expired PC');

    DB::table('tally_pairing_codes')
        ->where('id', $generated['pairing_code']->id)
        ->update(['expires_at' => now()->subMinute()]);

    $response = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.13'])
        ->postJson('/api/tally-sync/v1/pair', [
            'pairing_code' => $generated['code'],
            'machine_name' => 'LATE-PC',
            'os_version' => 'Windows 11',
            'agent_version' => '1.0.0',
        ]);

    $response->assertStatus(401)
        ->assertJsonPath('error', 'invalid_pairing_code');
});

// ============================================================================
// Per-IP Lockout And Global Circuit Breaker Revocation
// ============================================================================

it('bans an ip for 15 minutes after 5 invalid pairing guesses', function () {
    $valid = app(PairingService::class)->generateCode(null, 'Legitimate PC');

    $attackerIp = '198.51.100.55';

    for ($attempt = 1; $attempt <= 4; $attempt++) {
        $this->withServerVariables(['REMOTE_ADDR' => $attackerIp])
            ->postJson('/api/tally-sync/v1/pair', [
                'pairing_code' => 'AAAA-BBBB',
                'machine_name' => 'ATTACKER-PC',
                'os_version' => 'Windows 11',
                'agent_version' => '1.0.0',
            ])
            ->assertStatus(401);
    }

    $this->withServerVariables(['REMOTE_ADDR' => $attackerIp])
        ->postJson('/api/tally-sync/v1/pair', [
            'pairing_code' => 'AAAA-BBBB',
            'machine_name' => 'ATTACKER-PC',
            'os_version' => 'Windows 11',
            'agent_version' => '1.0.0',
        ])
        ->assertStatus(429)
        ->assertJsonPath('error', 'pairing_ip_banned');

    expect(Cache::has("tally:pair:ip_ban:{$attackerIp}"))->toBeTrue();

    config()->set('tally-sync.rate_limits.pair_per_minute', 50);

    $this->withServerVariables(['REMOTE_ADDR' => $attackerIp])
        ->postJson('/api/tally-sync/v1/pair', [
            'pairing_code' => $valid['code'],
            'machine_name' => 'ATTACKER-PC',
            'os_version' => 'Windows 11',
            'agent_version' => '1.0.0',
        ])
        ->assertStatus(429)
        ->assertJsonPath('error', 'pairing_ip_banned');
});

it('revokes all active pairing codes globally after 10 invalid attempts across ips', function () {
    $activeCode = app(PairingService::class)->generateCode(null, 'Waiting PC');

    for ($ipIndex = 1; $ipIndex <= 5; $ipIndex++) {
        $ip = "203.0.113.{$ipIndex}";

        for ($guess = 1; $guess <= 2; $guess++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/api/tally-sync/v1/pair', [
                    'pairing_code' => 'ZZZZ-9999',
                    'machine_name' => 'BOT-PC',
                    'os_version' => 'Windows 11',
                    'agent_version' => '1.0.0',
                ])
                ->assertStatus(401);
        }
    }

    $activeCode['pairing_code']->refresh();

    expect($activeCode['pairing_code']->revoked_at)->not->toBeNull();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
        ->postJson('/api/tally-sync/v1/pair', [
            'pairing_code' => $activeCode['code'],
            'machine_name' => 'LEGIT-PC',
            'os_version' => 'Windows 11',
            'agent_version' => '1.0.0',
        ])
        ->assertStatus(401)
        ->assertJsonPath('error', 'invalid_pairing_code');
});
