<?php

use Aws\S3\S3Client;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use OpenTally\BagistoTallySync\Events\TallyBackupVerified;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyBackupSnapshot;
use OpenTally\BagistoTallySync\Models\TallyCommunicationLog;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Repositories\TallyBackupSnapshotRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCommunicationLogRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Services\BackupService;

beforeEach(function () {
    Cache::flush();
    Storage::fake('private');
    config()->set('tally-sync.backup_disk', 'private');
    config()->set('tally-sync.backup_prefix', 'tally-backups');
});

// ============================================================================
// Streaming Chunked Cloud Backup Lifecycle, Integrity, And IDOR Guards
// ============================================================================

it('executes full relay backup init, streaming chunk PUT, status resume, complete, signed download, and blocks IDOR/413/422', function () {
    Event::fake([TallyBackupVerified::class]);

    $agent1 = $this->pairTestAgent();
    $agent2 = $this->pairTestAgent();

    $company1 = $this->registerTestCompany($agent1['device_token'], $agent1['hmac_secret']);
    $companyId = $company1['tally_company_id'];

    $chunk0 = random_bytes(131072);
    $chunk1 = random_bytes(65536);
    $fullArchive = $chunk0.$chunk1;
    $fullSha256 = hash('sha256', $fullArchive);

    $backupUuid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/backups/init',
        [
            'tally_company_id' => $companyId,
            'backup_uuid' => $backupUuid,
            'company_folder_number' => '100001',
            'snapshot_method' => 'quiescent_verified',
            'alt_mst_id' => 100,
            'alt_vch_id' => 250,
            'uncompressed_bytes' => 500000,
            'encrypted_bytes' => strlen($fullArchive),
            'file_count' => 14,
            'chunk_size_bytes' => 131072,
            'total_chunks' => 2,
            'encryption_alg' => 'aes-256-gcm-chunked',
            'kdf_alg' => 'argon2id',
            'key_fingerprint' => '0123456789abcdef',
        ],
        $agent1['device_token'],
        $agent1['hmac_secret'],
    )->assertOk()
        ->assertJsonPath('backup_uuid', $backupUuid)
        ->assertJsonPath('upload_mode', 'relay')
        ->assertJsonPath('uploaded_chunks', []);

    $chunk0Path = "/api/tally-sync/v1/backups/{$backupUuid}/chunks/0";
    $chunk0Sha = hash('sha256', $chunk0);

    $idorHeaders = $this->signTallyHeaders(
        'PUT',
        $chunk0Path,
        '',
        $agent2['device_token'],
        $agent2['hmac_secret'],
        null,
        null,
        '',
        $chunk0Sha
    );

    $idorServer = ['CONTENT_TYPE' => 'application/octet-stream'];
    foreach ($idorHeaders as $name => $value) {
        $idorServer['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $this->call('PUT', $chunk0Path, [], [], [], $idorServer, $chunk0)
        ->assertStatus(403)
        ->assertJsonPath('error', 'company_forbidden');

    $badSha = str_repeat('a', 64);
    $mismatchHeaders = $this->signTallyHeaders(
        'PUT',
        $chunk0Path,
        '',
        $agent1['device_token'],
        $agent1['hmac_secret'],
        null,
        null,
        '',
        $badSha
    );

    $mismatchServer = ['CONTENT_TYPE' => 'application/octet-stream'];
    foreach ($mismatchHeaders as $name => $value) {
        $mismatchServer['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $this->call('PUT', $chunk0Path, [], [], [], $mismatchServer, $chunk0)
        ->assertStatus(422)
        ->assertJsonPath('error', 'chunk_sha256_mismatch');

    config()->set('tally-sync.security.max_backup_chunk_bytes', 65536);

    $tooLargeHeaders = $this->signTallyHeaders(
        'PUT',
        $chunk0Path,
        '',
        $agent1['device_token'],
        $agent1['hmac_secret'],
        null,
        null,
        '',
        $chunk0Sha
    );

    $tooLargeServer = ['CONTENT_TYPE' => 'application/octet-stream'];
    foreach ($tooLargeHeaders as $name => $value) {
        $tooLargeServer['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $this->call('PUT', $chunk0Path, [], [], [], $tooLargeServer, $chunk0)
        ->assertStatus(413)
        ->assertJsonPath('error', 'chunk_too_large');

    config()->set('tally-sync.security.max_backup_chunk_bytes', 10485760);

    $good0Headers = $this->signTallyHeaders(
        'PUT',
        $chunk0Path,
        '',
        $agent1['device_token'],
        $agent1['hmac_secret'],
        null,
        null,
        '',
        $chunk0Sha
    );

    $good0Server = ['CONTENT_TYPE' => 'application/octet-stream'];
    foreach ($good0Headers as $name => $value) {
        $good0Server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $this->call('PUT', $chunk0Path, [], [], [], $good0Server, $chunk0)
        ->assertOk()
        ->assertJsonPath('uploaded_chunks', [0]);

    $statusPath = "/api/tally-sync/v1/backups/{$backupUuid}/status";
    $statusHeaders = $this->signTallyHeaders('GET', $statusPath, '', $agent1['device_token'], $agent1['hmac_secret']);

    $this->withHeaders($statusHeaders)
        ->get($statusPath)
        ->assertOk()
        ->assertJsonPath('uploaded_chunks', [0])
        ->assertJsonPath('status', 'uploading');

    $chunk1Path = "/api/tally-sync/v1/backups/{$backupUuid}/chunks/1";
    $chunk1Sha = hash('sha256', $chunk1);
    $good1Headers = $this->signTallyHeaders(
        'PUT',
        $chunk1Path,
        '',
        $agent1['device_token'],
        $agent1['hmac_secret'],
        null,
        null,
        '',
        $chunk1Sha
    );

    $good1Server = ['CONTENT_TYPE' => 'application/octet-stream'];
    foreach ($good1Headers as $name => $value) {
        $good1Server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $this->call('PUT', $chunk1Path, [], [], [], $good1Server, $chunk1)
        ->assertOk()
        ->assertJsonPath('uploaded_chunks', [0, 1]);

    $this->sendSignedTallyRequest(
        'POST',
        "/api/tally-sync/v1/backups/{$backupUuid}/complete",
        [
            'ciphertext_sha256' => $fullSha256,
            'encrypted_bytes' => strlen($fullArchive),
        ],
        $agent1['device_token'],
        $agent1['hmac_secret'],
    )->assertOk()
        ->assertJsonPath('status', 'verified');

    Event::assertDispatched(TallyBackupVerified::class, function (TallyBackupVerified $event) use ($backupUuid): bool {
        return $event->backupUuid === $backupUuid;
    });

    $snapshot = TallyBackupSnapshot::where('backup_uuid', $backupUuid)->firstOrFail();

    expect($snapshot->status)->toBe('verified')
        ->and(Storage::disk('private')->exists($snapshot->storage_path))->toBeTrue()
        ->and(Storage::disk('private')->get($snapshot->storage_path))->toBe($fullArchive);

    $dlPath = "/api/tally-sync/v1/backups/{$backupUuid}/download-url";
    $dlHeaders = $this->signTallyHeaders('GET', $dlPath, '', $agent1['device_token'], $agent1['hmac_secret']);

    $dlResp = $this->withHeaders($dlHeaders)
        ->get($dlPath)
        ->assertOk()
        ->assertJsonPath('ciphertext_sha256', $fullSha256);

    $signedUrl = (string) $dlResp->json('download_url');

    $downloadResponse = $this->get($signedUrl);
    $downloadResponse->assertOk();
    expect($downloadResponse->streamedContent())->toBe($fullArchive);

    $this->get($signedUrl.'tampered')->assertStatus(403);

    $backupService = app(BackupService::class);

    $share = $backupService->createCaShareLink($snapshot, 'chartered.accountant@example.com', 12);

    expect($share['is_encrypted'])->toBeTrue()
        ->and(TallyCommunicationLog::find($share['log_id'])->message_type)->toBe('backup_ca_share');
});

// ============================================================================
// GFS Retention Pruning, Integrity Check, RestrictOnDelete, And Safe Purge
// ============================================================================

it('enforces GFS retention without deleting newest verified backup and supports safe company purge', function () {
    $paired = $this->pairTestAgent();

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $company->update([
        'backup_policy_json' => [
            'keep_daily' => 2,
            'keep_weekly' => 1,
            'keep_monthly' => 1,
        ],
    ]);

    $snapshots = [];

    for ($i = 1; $i <= 5; $i++) {
        $uuid = sprintf('11111111-2222-4333-8444-55555555550%d', $i);

        $bytes = "encrypted-otbak-payload-{$i}";

        $path = "tally-backups/company-{$company->id}/{$uuid}.otbak";

        Storage::disk('private')->put($path, $bytes);

        $snapshots[$i] = TallyBackupSnapshot::create([
            'tally_company_id' => $company->id,
            'tally_agent_id' => $paired['agent_id'],
            'backup_uuid' => $uuid,
            'status' => 'verified',
            'snapshot_method' => 'quiescent_verified',
            'retention_tier' => $i === 1 ? 'pinned' : 'daily',
            'is_pinned' => $i === 1,
            'storage_disk' => 'private',
            'storage_path' => $path,
            'upload_mode' => 'relay',
            'chunk_size_bytes' => 8388608,
            'total_chunks' => 1,
            'encrypted_bytes' => strlen($bytes),
            'company_folder_number' => '100001',
            'key_fingerprint' => '0123456789abcdef',
            'ciphertext_sha256' => hash('sha256', $bytes),
            'verified_at' => now()->subDays(10 - $i),
        ]);
    }

    $service = app(BackupService::class);

    $verifyBefore = $service->verifyBackups($company->id);

    expect($verifyBefore['checked'])->toBe(5)
        ->and($verifyBefore['passed'])->toBe(5)
        ->and($verifyBefore['failed'])->toBeEmpty();

    $pruneSummary = $service->pruneBackups($company->id);

    expect($pruneSummary['pruned'])->toBe(1)
        ->and($pruneSummary['kept'])->toBe(4);

    expect($snapshots[1]->fresh()->status)->toBe('verified')
        ->and($snapshots[5]->fresh()->status)->toBe('verified')
        ->and($snapshots[2]->fresh()->status)->toBe('pruned')
        ->and(Storage::disk('private')->exists($snapshots[2]->storage_path))->toBeFalse();

    expect(fn () => $company->delete())->toThrow(RuntimeException::class);

    $purgeResult = $service->purgeCompanyWithBackups($company);

    expect($purgeResult['deleted_blobs'])->toBe(4)
        ->and(TallyCompany::find($company->id))->toBeNull()
        ->and(TallyBackupSnapshot::where('tally_company_id', $company->id)->count())->toBe(0);
});

// ============================================================================
// Presigned Multipart Resume Uses Strictly 0-Based Uploaded Chunk Indices
// ============================================================================

it('does not skip S3 part 1 when only 0-based chunk index 1 has been uploaded', function () {
    $paired = $this->pairTestAgent();

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $agent = TallyAgent::findOrFail($paired['agent_id']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    config()->set('filesystems.disks.s3_test_backup', [
        'driver' => 's3',
        'bucket' => 'opentally-test-bucket',
        'region' => 'auto',
        'key' => 'test-access-key',
        'secret' => 'test-secret-key',
        'endpoint' => 'https://r2.example.test',
        'use_path_style_endpoint' => true,
    ]);

    $snapshot = TallyBackupSnapshot::create([
        'tally_company_id' => $company->id,
        'tally_agent_id' => $agent->id,
        'backup_uuid' => '22222222-3333-4444-8555-666666666666',
        'status' => 'uploading',
        'snapshot_method' => 'quiescent_verified',
        'retention_tier' => 'daily',
        'is_pinned' => false,
        'storage_disk' => 's3_test_backup',
        'storage_path' => "tally-backups/company-{$company->id}/22222222-3333-4444-8555-666666666666.otbak",
        'upload_mode' => 'presigned_multipart',
        'multipart_upload_id' => 'multipart-upload-001',
        'chunk_size_bytes' => 8388608,
        'total_chunks' => 3,
        'uploaded_chunks_json' => [1],
        'encrypted_bytes' => 25165824,
        'company_folder_number' => '100001',
        'key_fingerprint' => '0123456789abcdef',
    ]);

    $service = app(BackupService::class);

    $statusWhenChunk1Uploaded = $service->getStatus($agent, $snapshot->backup_uuid);

    expect($statusWhenChunk1Uploaded['uploaded_chunks'])->toBe([1])
        ->and(array_column($statusWhenChunk1Uploaded['presigned_parts'], 'part_number'))->toBe([1, 3])
        ->and($statusWhenChunk1Uploaded['presigned_parts'][0]['url'])->toContain('partNumber=1')
        ->and($statusWhenChunk1Uploaded['presigned_parts'][1]['url'])->toContain('partNumber=3');

    $snapshot->update(['uploaded_chunks_json' => [0]]);

    $statusWhenChunk0Uploaded = $service->getStatus($agent, $snapshot->backup_uuid);

    expect($statusWhenChunk0Uploaded['uploaded_chunks'])->toBe([0])
        ->and(array_column($statusWhenChunk0Uploaded['presigned_parts'], 'part_number'))->toBe([2, 3]);
});

// ============================================================================
// Cloudflare R2 AWS SDK v3.401+ Checksum Compatibility
// ============================================================================

it('configures when_required checksum settings on S3Client by default and respects disk overrides', function () {
    config()->set('filesystems.disks.s3_r2_defaults', [
        'driver' => 's3',
        'bucket' => 'opentally-r2-defaults',
        'region' => 'auto',
        'key' => 'test-access-key',
        'secret' => 'test-secret-key',
        'endpoint' => 'https://r2.example.test',
        'use_path_style_endpoint' => true,
    ]);

    config()->set('filesystems.disks.s3_custom_checksums', [
        'driver' => 's3',
        'bucket' => 'opentally-custom-checksums',
        'region' => 'ap-south-1',
        'key' => 'test-access-key',
        'secret' => 'test-secret-key',
        'request_checksum_calculation' => 'when_supported',
        'response_checksum_validation' => 'when_supported',
    ]);

    $service = app(BackupService::class);
    $createClient = new ReflectionMethod(BackupService::class, 'createS3Client');

    $defaultClient = $createClient->invoke($service, 's3_r2_defaults');
    $customClient = $createClient->invoke($service, 's3_custom_checksums');

    expect($defaultClient)->toBeInstanceOf(S3Client::class)
        ->and($defaultClient->getConfig('request_checksum_calculation'))->toBe('when_required')
        ->and($defaultClient->getConfig('response_checksum_validation'))->toBe('when_required')
        ->and($customClient)->toBeInstanceOf(S3Client::class)
        ->and($customClient->getConfig('request_checksum_calculation'))->toBe('when_supported')
        ->and($customClient->getConfig('response_checksum_validation'))->toBe('when_supported');
});

// ============================================================================
// Cloudflare R2 Long Multipart Upload IDs And Failed Completion Recovery
// ============================================================================

it('persists 400-character Cloudflare R2 multipart_upload_id untruncated and marks failed completions', function () {
    $paired = $this->pairTestAgent();

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $agent = TallyAgent::findOrFail($paired['agent_id']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    config()->set('filesystems.disks.s3_r2_long_id', [
        'driver' => 's3',
        'bucket' => 'opentally-r2-long-id',
        'region' => 'auto',
        'key' => 'test-access-key',
        'secret' => 'test-secret-key',
        'endpoint' => 'https://r2.example.test',
        'use_path_style_endpoint' => true,
    ]);

    $longUploadId = '2~'.str_repeat('AbCdEf0123456789-_', 22).'XY';

    expect(strlen($longUploadId))->toBe(400);

    $snapshot = TallyBackupSnapshot::create([
        'tally_company_id' => $company->id,
        'tally_agent_id' => $agent->id,
        'backup_uuid' => '33333333-4444-4555-8666-777777777777',
        'status' => TallyBackupSnapshot::STATUS_UPLOADING,
        'snapshot_method' => 'quiescent_verified',
        'retention_tier' => 'daily',
        'is_pinned' => false,
        'storage_disk' => 's3_r2_long_id',
        'storage_path' => "tally-backups/company-{$company->id}/33333333-4444-4555-8666-777777777777.otbak",
        'upload_mode' => 'presigned_multipart',
        'multipart_upload_id' => $longUploadId,
        'chunk_size_bytes' => 8388608,
        'total_chunks' => 2,
        'uploaded_chunks_json' => [],
        'encrypted_bytes' => 10494681,
        'company_folder_number' => '100088',
        'key_fingerprint' => '0123456789abcdef',
    ]);

    $reloaded = $snapshot->fresh();

    expect($reloaded->multipart_upload_id)->toBe($longUploadId)
        ->and(strlen((string) $reloaded->multipart_upload_id))->toBe(400);

    $status = app(BackupService::class)->getStatus($agent, $snapshot->backup_uuid);

    expect($status['presigned_parts'])->toHaveCount(2)
        ->and($status['presigned_parts'][0]['url'])->toContain(rawurlencode($longUploadId));

    $failingService = new class(app(TallyBackupSnapshotRepository::class), app(TallyCompanyRepository::class), app(TallyCommunicationLogRepository::class)) extends BackupService
    {
        /**
         * Snapshot status observed when S3 multipart completion started.
         */
        public ?string $observedStatus = null;

        /**
         * Multipart upload identifier observed when S3 multipart completion started.
         */
        public ?string $observedUploadId = null;

        /**
         * Simulate a provider failure during S3 multipart upload completion.
         *
         * @param  array<int, array<string, mixed>>  $parts
         */
        protected function completeS3MultipartUpload(TallyBackupSnapshot $snapshot, array $parts): int
        {
            $this->observedStatus = $snapshot->fresh()?->status;
            $this->observedUploadId = $snapshot->multipart_upload_id;

            throw new RuntimeException('Simulated Cloudflare R2 NoSuchUpload failure.');
        }
    };

    expect(fn () => $failingService->completeBackup($agent, $snapshot->backup_uuid, [
        'ciphertext_sha256' => str_repeat('b', 64),
        'encrypted_bytes' => 10494681,
        'parts' => [
            ['part_number' => 1, 'etag' => 'etag-part-1'],
            ['part_number' => 2, 'etag' => 'etag-part-2'],
        ],
    ]))->toThrow(RuntimeException::class, 'Simulated Cloudflare R2 NoSuchUpload failure.');

    expect($failingService->observedStatus)->toBe(TallyBackupSnapshot::STATUS_VERIFYING)
        ->and($failingService->observedUploadId)->toBe($longUploadId)
        ->and($snapshot->fresh()->status)->toBe(TallyBackupSnapshot::STATUS_FAILED);
});
