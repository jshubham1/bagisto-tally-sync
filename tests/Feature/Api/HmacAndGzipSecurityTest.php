<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use OpenTally\BagistoTallySync\Http\Middleware\AuthenticateTallyAgent;
use OpenTally\BagistoTallySync\Http\Middleware\VerifyTallyHmac;

beforeEach(function () {
    Cache::flush();
});

// ============================================================================
// Bearer Authentication And Canonical HMAC Verification
// ============================================================================

it('rejects unauthenticated requests and verifies canonical hmac signatures with idempotency binding', function () {
    $this->postJson('/api/tally-sync/v1/heartbeat', [])
        ->assertStatus(401)
        ->assertJsonPath('error', 'unauthenticated');

    $paired = $this->pairTestAgent();

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/heartbeat',
        [
            'tally_app_name' => 'TallyPrime',
            'tally_version' => '7.1',
            'tally_edition' => 'Silver',
            'is_educational_mode' => false,
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
    )->assertOk()
        ->assertJsonPath('agent_id', $paired['agent_id']);

    $json = (string) json_encode(['tally_app_name' => 'TallyPrime']);

    $headers = $this->signTallyHeaders(
        'POST',
        '/api/tally-sync/v1/heartbeat',
        $json,
        $paired['device_token'],
        $paired['hmac_secret'],
        time(),
        'nonce-tampered-idemp',
        'idemp-original'
    );

    $headers['X-Idempotency-Key'] = 'idemp-mutated';

    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $this->call('POST', '/api/tally-sync/v1/heartbeat', [], [], [], $server, $json)
        ->assertStatus(401)
        ->assertJsonPath('error', 'invalid_signature');
});

it('rejects timestamps outside the 300-second clock skew window and replayed nonces', function () {
    $paired = $this->pairTestAgent();

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/heartbeat',
        ['tally_version' => '7.1'],
        $paired['device_token'],
        $paired['hmac_secret'],
        '',
        false,
        time() - 305,
    )->assertStatus(401)
        ->assertJsonPath('error', 'clock_skew_exceeded');

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/heartbeat',
        ['tally_version' => '7.1'],
        $paired['device_token'],
        $paired['hmac_secret'],
        '',
        false,
        time() + 305,
    )->assertStatus(401)
        ->assertJsonPath('error', 'clock_skew_exceeded');

    $fixedNonce = 'fixed-nonce-'.bin2hex(random_bytes(8));

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/heartbeat',
        ['tally_version' => '7.1'],
        $paired['device_token'],
        $paired['hmac_secret'],
        '',
        false,
        time(),
        $fixedNonce,
    )->assertOk();

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/heartbeat',
        ['tally_version' => '7.1'],
        $paired['device_token'],
        $paired['hmac_secret'],
        '',
        false,
        time(),
        $fixedNonce,
    )->assertStatus(401)
        ->assertJsonPath('error', 'nonce_replayed');
});

// ============================================================================
// Streaming Gzip Inflation And Gzip Bomb Defense
// ============================================================================

it('inflates valid gzip payloads and aborts gzip bombs exceeding 16 mb with 413', function () {
    $paired = $this->pairTestAgent();

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/heartbeat',
        [
            'tally_app_name' => 'TallyPrime',
            'tally_version' => '7.1',
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        '',
        true,
    )->assertOk()
        ->assertJsonPath('agent_id', $paired['agent_id']);

    $bombInflated = '{"padding":"'.str_repeat('A', 17 * 1024 * 1024).'"}';

    $bombCompressed = (string) gzencode($bombInflated, 9);

    expect(strlen($bombCompressed))->toBeLessThan(100000);

    $headers = $this->signTallyHeaders(
        'POST',
        '/api/tally-sync/v1/heartbeat',
        $bombCompressed,
        $paired['device_token'],
        $paired['hmac_secret'],
    );

    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_CONTENT_ENCODING' => 'gzip',
    ];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $this->call('POST', '/api/tally-sync/v1/heartbeat', [], [], [], $server, $bombCompressed)
        ->assertStatus(413)
        ->assertJsonPath('error', 'payload_too_large');

    $corrupt = 'not-a-valid-gzip-stream';

    $corruptHeaders = $this->signTallyHeaders(
        'POST',
        '/api/tally-sync/v1/heartbeat',
        $corrupt,
        $paired['device_token'],
        $paired['hmac_secret'],
    );

    $corruptServer = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_CONTENT_ENCODING' => 'gzip',
    ];

    foreach ($corruptHeaders as $name => $value) {
        $corruptServer['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $this->call('POST', '/api/tally-sync/v1/heartbeat', [], [], [], $corruptServer, $corrupt)
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_gzip');
});

// ============================================================================
// Zero-Buffering Binary Backup Chunk HMAC Verification
// ============================================================================

it('verifies binary backup chunk puts using x-chunk-sha256 directly without body buffering', function () {
    Route::put('/api/tally-sync/v1/backups/{uuid}/chunks/{index}', function (Request $request) {
        return response()->json([
            'verified_chunk_sha256' => $request->attributes->get('tally_body_sha256'),
        ]);
    })->middleware([
        AuthenticateTallyAgent::class,
        VerifyTallyHmac::class,
    ])->name('tally_sync.api.backups.chunks.upload');

    $paired = $this->pairTestAgent();

    $binaryChunk = random_bytes(2048);

    $chunkSha = hash('sha256', $binaryChunk);

    $path = '/api/tally-sync/v1/backups/11111111-2222-3333-4444-555555555555/chunks/0';

    $headers = $this->signTallyHeaders(
        'PUT',
        $path,
        '',
        $paired['device_token'],
        $paired['hmac_secret'],
        time(),
        null,
        '',
        $chunkSha,
    );

    $server = ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $this->call('PUT', $path, [], [], [], $server, $binaryChunk)
        ->assertOk()
        ->assertJsonPath('verified_chunk_sha256', $chunkSha);

    $missingShaHeaders = $this->signTallyHeaders(
        'PUT',
        $path,
        $binaryChunk,
        $paired['device_token'],
        $paired['hmac_secret'],
    );

    $missingServer = ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'];

    foreach ($missingShaHeaders as $name => $value) {
        $missingServer['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $this->call('PUT', $path, [], [], [], $missingServer, $binaryChunk)
        ->assertStatus(422)
        ->assertJsonPath('error', 'invalid_chunk_sha256');
});
