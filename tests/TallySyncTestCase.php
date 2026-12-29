<?php

namespace OpenTally\BagistoTallySync\Tests;

use Illuminate\Testing\TestResponse;
use OpenTally\BagistoTallySync\Services\PairingService;
use OpenTally\BagistoTallySync\Support\TallyLocale;
use Webkul\Admin\Tests\AdminTestCase;

class TallySyncTestCase extends AdminTestCase
{
    /**
     * Reset scoped Tally locale state before each test case.
     */
    protected function setUp(): void
    {
        parent::setUp();

        TallyLocale::reset();
    }

    /**
     * Reset scoped Tally locale state after each test case.
     */
    protected function tearDown(): void
    {
        TallyLocale::reset();

        parent::tearDown();
    }

    /**
     * Generate a one-time pairing code and redeem it to obtain live agent credentials.
     *
     * @return array{agent_id: int, device_token: string, hmac_secret: string, config: array<string, mixed>}
     */
    protected function pairTestAgent(?int $adminId = null, string $clientIp = '127.0.0.1'): array
    {
        /** @var PairingService $pairingService */
        $pairingService = app(PairingService::class);

        $generated = $pairingService->generateCode($adminId, 'Test Counter PC');

        return $pairingService->redeemCode(
            $generated['code'],
            [
                'name' => 'Counter PC 1',
                'machine_name' => 'COUNTER-PC-01',
                'os_version' => 'Windows 11 24H2',
                'agent_version' => '1.0.0',
            ],
            $clientIp
        );
    }

    /**
     * Build signed OpenTally Wire Protocol v1.1 headers for an agent request.
     *
     * @return array<string, string>
     */
    protected function signTallyHeaders(
        string $method,
        string $path,
        string $rawBody,
        string $deviceToken,
        string $hmacSecret,
        ?int $timestamp = null,
        ?string $nonce = null,
        string $idempotencyKey = '',
        ?string $chunkSha256 = null,
    ): array {
        $ts = (string) ($timestamp ?? time());

        $resolvedNonce = $nonce ?? bin2hex(random_bytes(16));

        $bodySha = $chunkSha256 ?? hash('sha256', $rawBody);

        $canonical = implode("\n", [
            strtoupper($method),
            $path,
            $ts,
            $resolvedNonce,
            $idempotencyKey,
            $bodySha,
        ]);

        $signature = hash_hmac('sha256', $canonical, $hmacSecret);

        $headers = [
            'Authorization' => 'Bearer '.$deviceToken,
            'X-Tally-Timestamp' => $ts,
            'X-Tally-Nonce' => $resolvedNonce,
            'X-Tally-Signature' => $signature,
            'Accept' => 'application/json',
        ];

        if ($idempotencyKey !== '') {
            $headers['X-Idempotency-Key'] = $idempotencyKey;
        }

        if ($chunkSha256 !== null) {
            $headers['X-Chunk-Sha256'] = $chunkSha256;
        }

        return $headers;
    }

    /**
     * Send a signed JSON or gzip-compressed JSON request to a Wire API v1.1 endpoint.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function sendSignedTallyRequest(
        string $method,
        string $uri,
        array $payload,
        string $deviceToken,
        string $hmacSecret,
        string $idempotencyKey = '',
        bool $gzip = false,
        ?int $timestamp = null,
        ?string $nonce = null,
    ): TestResponse {
        $json = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $rawBody = $gzip ? (string) gzencode($json) : $json;

        $path = (string) parse_url($uri, PHP_URL_PATH);

        $headers = $this->signTallyHeaders(
            $method,
            $path,
            $rawBody,
            $deviceToken,
            $hmacSecret,
            $timestamp,
            $nonce,
            $idempotencyKey,
        );

        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        if ($gzip) {
            $server['HTTP_CONTENT_ENCODING'] = 'gzip';
        }

        return $this->call($method, $uri, [], [], [], $server, $rawBody);
    }

    /**
     * Register a sample Tally company via the signed wire endpoint and return the decoded response.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function registerTestCompany(string $deviceToken, string $hmacSecret, array $overrides = []): array
    {
        $payload = array_merge([
            'company_guid' => 'cmp-guid-'.bin2hex(random_bytes(6)),
            'company_number' => '100001',
            'name' => 'Acme Hardware Traders',
            'formal_name' => 'Acme Hardware Traders Pvt Ltd',
            'gstin' => '08AABCU9603R1ZM',
            'state_name' => 'Rajasthan',
            'books_from' => '2026-04-01',
            'starting_from' => '2026-04-01',
            'ending_at' => '2027-03-31',
        ], $overrides);

        $response = $this->sendSignedTallyRequest(
            'POST',
            '/api/tally-sync/v1/companies/register',
            $payload,
            $deviceToken,
            $hmacSecret,
        );

        $response->assertOk();

        return $response->json();
    }
}
