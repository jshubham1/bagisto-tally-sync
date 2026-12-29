<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Services\TokenRotationService;

beforeEach(function () {
    Cache::flush();
});

// ============================================================================
// Dual-Credential Zero-Downtime Token Rotation
// ============================================================================

it('supports dual-credential 5-minute grace window on rotation and rejects expired prior tokens', function () {
    $paired = $this->pairTestAgent();

    $agent = TallyAgent::findOrFail($paired['agent_id']);

    app(TokenRotationService::class)->requestRotation($agent);

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/heartbeat',
        ['tally_version' => '7.1'],
        $paired['device_token'],
        $paired['hmac_secret'],
    )->assertOk()
        ->assertJsonPath('rotate_credentials', true);

    $rotateResponse = $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/token/rotate',
        [],
        $paired['device_token'],
        $paired['hmac_secret'],
    );

    $rotateResponse->assertOk()
        ->assertJsonStructure([
            'agent_id',
            'device_token',
            'hmac_secret',
            'previous_credentials_expires_at',
        ]);

    $newToken = $rotateResponse->json('device_token');

    $newSecret = $rotateResponse->json('hmac_secret');

    expect($newToken)->not->toBe($paired['device_token'])
        ->and($newSecret)->not->toBe($paired['hmac_secret']);

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/heartbeat',
        ['tally_version' => '7.1'],
        $paired['device_token'],
        $paired['hmac_secret'],
    )->assertOk()
        ->assertJsonPath('rotate_credentials', false);

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/heartbeat',
        ['tally_version' => '7.1'],
        $newToken,
        $newSecret,
    )->assertOk()
        ->assertJsonPath('rotate_credentials', false);

    DB::table('tally_agents')
        ->where('id', $agent->id)
        ->update(['previous_credentials_expires_at' => now()->subSecond()]);

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/heartbeat',
        ['tally_version' => '7.1'],
        $paired['device_token'],
        $paired['hmac_secret'],
    )->assertStatus(401)
        ->assertJsonPath('error', 'unauthenticated');

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/heartbeat',
        ['tally_version' => '7.1'],
        $newToken,
        $newSecret,
    )->assertOk();
});

// ============================================================================
// Instant Revocation Of Active And Grace-Window Credentials
// ============================================================================

it('immediately revokes both active and grace-window credentials on revoke', function () {
    $paired = $this->pairTestAgent();

    $rotateResponse = $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/token/rotate',
        [],
        $paired['device_token'],
        $paired['hmac_secret'],
    )->assertOk();

    $agent = TallyAgent::findOrFail($paired['agent_id']);

    app(TokenRotationService::class)->revoke($agent);

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/heartbeat',
        [],
        $paired['device_token'],
        $paired['hmac_secret'],
    )->assertStatus(401);

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/heartbeat',
        [],
        $rotateResponse->json('device_token'),
        $rotateResponse->json('hmac_secret'),
    )->assertStatus(401);
});
