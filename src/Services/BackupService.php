<?php

namespace OpenTally\BagistoTallySync\Services;

use Aws\S3\S3Client;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use OpenTally\BagistoTallySync\Events\TallyBackupVerified;
use OpenTally\BagistoTallySync\Exceptions\BackupException;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyBackupSnapshot;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Repositories\TallyBackupSnapshotRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCommunicationLogRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Support\InputNormalizer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class BackupService
{
    /**
     * Supported zero-torn snapshot acquisition methods.
     *
     * @var array<int, string>
     */
    public const ALLOWED_SNAPSHOT_METHODS = [
        'vss',
        'quiescent_verified',
        'offline_closed',
    ];

    /**
     * Streaming read buffer size in bytes (64 KiB).
     *
     * @var int
     */
    private const STREAM_BUFFER_BYTES = 65536;

    /**
     * Create a new service instance.
     */
    public function __construct(
        protected TallyBackupSnapshotRepository $snapshotRepository,
        protected TallyCompanyRepository $companyRepository,
        protected TallyCommunicationLogRepository $communicationLogRepository,
    ) {}

    /**
     * Initialize or resume an encrypted cloud backup session in presigned multipart or relay mode.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function initBackup(TallyAgent $agent, array $payload): array
    {
        $company = $this->companyRepository->findForAgent((int) $payload['tally_company_id'], (int) $agent->id);

        if (! $company) {
            throw new BackupException(
                'company_forbidden',
                trans('tally_sync::app.api.company-forbidden'),
                403
            );
        }

        $backupUuid = strtolower(trim((string) $payload['backup_uuid']));

        $existing = $this->findByUuid($backupUuid);

        if ($existing instanceof TallyBackupSnapshot) {
            if ((int) $existing->tally_company_id !== (int) $company->id) {
                throw new BackupException(
                    'backup_forbidden',
                    'Backup UUID belongs to a different Tally company.',
                    403
                );
            }

            $uploadedChunks = $this->normalizedUploadedChunks($existing);

            return [
                'backup_uuid' => $existing->backup_uuid,
                'upload_mode' => $existing->upload_mode,
                'chunk_size_bytes' => (int) $existing->chunk_size_bytes,
                'presigned_parts' => $existing->upload_mode === 'presigned_multipart'
                    ? $this->generatePresignedPartUrls($existing, $uploadedChunks)
                    : [],
                'uploaded_chunks' => $uploadedChunks,
            ];
        }

        $disk = (string) config('tally-sync.backup_disk', 'private');

        $prefix = trim((string) config('tally-sync.backup_prefix', 'tally-backups'), '/');

        $storagePath = "{$prefix}/company-{$company->id}/{$backupUuid}.otbak";

        $defaultChunkSize = (int) config('tally-sync.security.default_backup_chunk_bytes', 8388608);

        $maxChunkSize = (int) config('tally-sync.security.max_backup_chunk_bytes', 10485760);

        $chunkSizeBytes = max(65536, min($maxChunkSize, (int) ($payload['chunk_size_bytes'] ?? $defaultChunkSize)));

        $totalChunks = max(1, (int) $payload['total_chunks']);

        $uploadMode = $this->isS3BackedDisk($disk) ? 'presigned_multipart' : 'relay';

        $multipartUploadId = null;

        if ($uploadMode === 'presigned_multipart') {
            $multipartUploadId = $this->startS3MultipartUpload($disk, $storagePath);
        }

        $snapshot = $this->snapshotRepository->create([
            'tally_company_id' => (int) $company->id,
            'tally_agent_id' => (int) $agent->id,
            'backup_uuid' => $backupUuid,
            'status' => 'uploading',
            'snapshot_method' => (string) $payload['snapshot_method'],
            'retention_tier' => 'daily',
            'is_pinned' => false,
            'storage_disk' => $disk,
            'storage_path' => $storagePath,
            'upload_mode' => $uploadMode,
            'multipart_upload_id' => $multipartUploadId,
            'chunk_size_bytes' => $chunkSizeBytes,
            'total_chunks' => $totalChunks,
            'uploaded_chunks_json' => [],
            'uncompressed_bytes' => max(0, (int) ($payload['uncompressed_bytes'] ?? 0)),
            'encrypted_bytes' => max(0, (int) ($payload['encrypted_bytes'] ?? 0)),
            'file_count' => max(0, (int) ($payload['file_count'] ?? 0)),
            'alt_mst_id' => InputNormalizer::nullableInt($payload['alt_mst_id'] ?? null),
            'alt_vch_id' => InputNormalizer::nullableInt($payload['alt_vch_id'] ?? null),
            'tally_version' => InputNormalizer::nullableString($payload['tally_version'] ?? null, 64),
            'company_folder_number' => mb_substr(trim((string) $payload['company_folder_number']), 0, 32),
            'encryption_alg' => InputNormalizer::nullableString($payload['encryption_alg'] ?? null, 32) ?? 'aes-256-gcm-chunked',
            'kdf_alg' => InputNormalizer::nullableString($payload['kdf_alg'] ?? null, 32) ?? 'argon2id',
            'key_fingerprint' => substr(strtolower(trim((string) $payload['key_fingerprint'])), 0, 16),
            'manifest_json' => is_array($payload['manifest_json'] ?? null) ? $payload['manifest_json'] : null,
        ]);

        $this->companyRepository->update([
            'backup_requested_at' => null,
        ], $company->id);

        return [
            'backup_uuid' => $snapshot->backup_uuid,
            'upload_mode' => $snapshot->upload_mode,
            'chunk_size_bytes' => (int) $snapshot->chunk_size_bytes,
            'presigned_parts' => $uploadMode === 'presigned_multipart'
                ? $this->generatePresignedPartUrls($snapshot, [])
                : [],
            'uploaded_chunks' => [],
        ];
    }

    /**
     * Stream a binary relay chunk directly to temp storage, verify SHA-256 and size, and atomically record it.
     *
     * @param  resource  $inputStream
     * @return array{backup_uuid: string, chunk_index: int, chunk_sha256: string, uploaded_chunks: array<int, int>}
     */
    public function uploadChunk(
        TallyAgent $agent,
        string $backupUuid,
        int $chunkIndex,
        string $expectedSha256,
        mixed $inputStream,
    ): array {
        $snapshot = $this->resolveOwnedSnapshot($agent, $backupUuid);

        if ($snapshot->upload_mode !== 'relay') {
            throw new BackupException(
                'invalid_upload_mode',
                'Chunk relay uploads are only accepted for relay-mode backup sessions.',
                422
            );
        }

        if ($snapshot->status !== 'uploading') {
            throw new BackupException(
                'backup_not_uploading',
                'Backup session is no longer accepting chunks.',
                409
            );
        }

        if (
            $chunkIndex < 0
            || $chunkIndex >= (int) $snapshot->total_chunks
        ) {
            throw new BackupException(
                'invalid_chunk_index',
                "Chunk index {$chunkIndex} is outside expected range 0..".((int) $snapshot->total_chunks - 1).'.',
                422
            );
        }

        if (! is_resource($inputStream)) {
            throw new BackupException(
                'invalid_chunk_stream',
                'Unable to open binary chunk stream.',
                400
            );
        }

        $maxChunkBytes = (int) config('tally-sync.security.max_backup_chunk_bytes', 10485760);

        $tempPath = tempnam(sys_get_temp_dir(), 'otbak_chunk_');

        if ($tempPath === false) {
            throw new BackupException('temp_file_failed', 'Unable to allocate temporary chunk buffer.', 500);
        }

        $tempHandle = fopen($tempPath, 'wb');

        if ($tempHandle === false) {
            @unlink($tempPath);

            throw new BackupException('temp_file_failed', 'Unable to open temporary chunk buffer.', 500);
        }

        $hashContext = hash_init('sha256');

        $bytesWritten = 0;

        try {
            while (! feof($inputStream)) {
                $buffer = fread($inputStream, self::STREAM_BUFFER_BYTES);

                if (
                    $buffer === false
                    || $buffer === ''
                ) {
                    continue;
                }

                $bytesWritten += strlen($buffer);

                if ($bytesWritten > $maxChunkBytes) {
                    fclose($tempHandle);
                    @unlink($tempPath);

                    throw new BackupException(
                        'chunk_too_large',
                        trans('tally_sync::app.api.payload-too-large'),
                        413
                    );
                }

                hash_update($hashContext, $buffer);

                fwrite($tempHandle, $buffer);
            }

            fclose($tempHandle);

            $actualSha256 = hash_final($hashContext);

            if (! hash_equals(strtolower(trim($expectedSha256)), $actualSha256)) {
                @unlink($tempPath);

                throw new BackupException(
                    'chunk_sha256_mismatch',
                    'Streamed chunk SHA-256 digest does not match X-Chunk-Sha256 header.',
                    422
                );
            }

            $chunkStoragePath = $this->chunkPath($snapshot, $chunkIndex);

            $readHandle = fopen($tempPath, 'rb');

            if ($readHandle === false) {
                @unlink($tempPath);

                throw new BackupException('chunk_store_failed', 'Failed to reopen staged chunk for storage.', 500);
            }

            try {
                Storage::disk($snapshot->storage_disk)->writeStream($chunkStoragePath, $readHandle);
            } finally {
                fclose($readHandle);
            }
        } finally {
            @unlink($tempPath);
        }

        $lockSeconds = (int) config('tally-sync.security.backup_lock_seconds', 30);

        $lock = Cache::lock("tally-backup:{$snapshot->backup_uuid}", $lockSeconds);

        try {
            $uploadedChunks = $lock->block(10, function () use ($snapshot, $chunkIndex): array {
                return DB::transaction(function () use ($snapshot, $chunkIndex): array {
                    $locked = $this->snapshotRepository
                        ->getModel()
                        ->newQuery()
                        ->where('id', $snapshot->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $chunks = $this->normalizedUploadedChunks($locked);

                    if (! in_array($chunkIndex, $chunks, true)) {
                        $chunks[] = $chunkIndex;
                        sort($chunks);
                    }

                    $locked->forceFill([
                        'uploaded_chunks_json' => $chunks,
                    ])->save();

                    return $chunks;
                });
            });
        } catch (LockTimeoutException) {
            throw new BackupException(
                'backup_lock_busy',
                'Backup metadata lock is busy. Please retry this chunk shortly.',
                423
            );
        }

        return [
            'backup_uuid' => $snapshot->backup_uuid,
            'chunk_index' => $chunkIndex,
            'chunk_sha256' => $actualSha256,
            'uploaded_chunks' => $uploadedChunks,
        ];
    }

    /**
     * Return uploaded chunk progress and fresh presigned part URLs for seamless resume.
     *
     * @return array<string, mixed>
     */
    public function getStatus(TallyAgent $agent, string $backupUuid): array
    {
        $snapshot = $this->resolveOwnedSnapshot($agent, $backupUuid);

        $uploadedChunks = $this->normalizedUploadedChunks($snapshot);

        $presignedParts = [];

        if (
            $snapshot->upload_mode === 'presigned_multipart'
            && $snapshot->status === 'uploading'
        ) {
            $presignedParts = $this->generatePresignedPartUrls($snapshot, $uploadedChunks);
        }

        return [
            'backup_uuid' => $snapshot->backup_uuid,
            'status' => $snapshot->status,
            'upload_mode' => $snapshot->upload_mode,
            'uploaded_chunks' => $uploadedChunks,
            'presigned_parts' => $presignedParts,
        ];
    }

    /**
     * Finalize a multipart or chunked relay backup, verify SHA-256, classify GFS tier, and emit event.
     *
     * @param  array<string, mixed>  $payload
     * @return array{backup_uuid: string, status: string, retention_tier: string}
     */
    public function completeBackup(TallyAgent $agent, string $backupUuid, array $payload): array
    {
        $snapshot = $this->resolveOwnedSnapshot($agent, $backupUuid);

        if ($snapshot->status === 'verified') {
            return [
                'backup_uuid' => $snapshot->backup_uuid,
                'status' => $snapshot->status,
                'retention_tier' => $snapshot->retention_tier,
            ];
        }

        $expectedSha256 = strtolower(trim((string) $payload['ciphertext_sha256']));

        $expectedBytes = max(0, (int) $payload['encrypted_bytes']);

        $lockSeconds = (int) config('tally-sync.security.backup_lock_seconds', 30);

        $lock = Cache::lock("tally-backup:{$snapshot->backup_uuid}", $lockSeconds);

        try {
            return $lock->block(15, function () use ($snapshot, $payload, $expectedSha256, $expectedBytes): array {
                $fresh = $this->snapshotRepository
                    ->getModel()
                    ->newQuery()
                    ->where('id', $snapshot->id)
                    ->firstOrFail();

                if ($fresh->status === 'verified') {
                    return [
                        'backup_uuid' => $fresh->backup_uuid,
                        'status' => $fresh->status,
                        'retention_tier' => $fresh->retention_tier,
                    ];
                }

                $this->snapshotRepository->update([
                    'status' => TallyBackupSnapshot::STATUS_VERIFYING,
                ], $fresh->id);

                try {
                    if ($fresh->upload_mode === 'presigned_multipart') {
                        $actualBytes = $this->completeS3MultipartUpload(
                            $fresh,
                            is_array($payload['parts'] ?? null) ? $payload['parts'] : []
                        );
                    } else {
                        $assembled = $this->assembleRelayChunks($fresh, $expectedSha256);

                        $actualBytes = $assembled['bytes'];
                    }

                    if (
                        $expectedBytes > 0
                        && $actualBytes !== $expectedBytes
                    ) {
                        throw new BackupException(
                            'backup_size_mismatch',
                            "Assembled backup size {$actualBytes} does not match expected {$expectedBytes} bytes.",
                            422
                        );
                    }

                    $retentionTier = $this->classifyRetentionTier($fresh);

                    return DB::transaction(function () use ($fresh, $expectedSha256, $actualBytes, $retentionTier): array {
                        $now = now();

                        $this->snapshotRepository->update([
                            'status' => TallyBackupSnapshot::STATUS_VERIFIED,
                            'retention_tier' => $retentionTier,
                            'ciphertext_sha256' => $expectedSha256,
                            'encrypted_bytes' => $actualBytes,
                            'verified_at' => $now,
                            'last_integrity_check_at' => $now,
                        ], $fresh->id);

                        $snapshotId = (int) $fresh->id;

                        $companyId = (int) $fresh->tally_company_id;

                        $uuid = $fresh->backup_uuid;

                        DB::afterCommit(static function () use ($snapshotId, $companyId, $uuid, $retentionTier): void {
                            TallyBackupVerified::dispatch($snapshotId, $companyId, $uuid, $retentionTier);
                        });

                        return [
                            'backup_uuid' => $uuid,
                            'status' => TallyBackupSnapshot::STATUS_VERIFIED,
                            'retention_tier' => $retentionTier,
                        ];
                    });
                } catch (Throwable $exception) {
                    $this->snapshotRepository->update([
                        'status' => TallyBackupSnapshot::STATUS_FAILED,
                    ], $fresh->id);

                    throw $exception;
                }
            });
        } catch (LockTimeoutException) {
            throw new BackupException(
                'backup_lock_busy',
                'Backup finalization lock is busy. Please retry shortly.',
                423
            );
        }
    }

    /**
     * Issue a short-lived presigned or signed streaming download URL for a verified backup.
     *
     * @return array{backup_uuid: string, download_url: string, expires_at: string, ciphertext_sha256: string, key_fingerprint: string}
     */
    public function issueDownloadUrl(TallyAgent $agent, string $backupUuid, int $ttlMinutes = 5): array
    {
        $snapshot = $this->resolveOwnedSnapshot($agent, $backupUuid);

        if ($snapshot->status !== 'verified') {
            throw new BackupException(
                'backup_not_verified',
                'Download URLs can only be issued for verified backup snapshots.',
                409
            );
        }

        return $this->buildSignedDownloadDescriptor($snapshot, max(1, min(60, $ttlMinutes)));
    }

    /**
     * Stream a verified encrypted .otbak archive directly from storage for a signed download request.
     */
    public function streamDownload(string $backupUuid): StreamedResponse
    {
        $snapshot = $this->findByUuid($backupUuid);

        if (
            ! $snapshot instanceof TallyBackupSnapshot
            || $snapshot->status !== 'verified'
        ) {
            throw new BackupException('backup_not_found', 'Verified backup snapshot not found.', 404);
        }

        $disk = Storage::disk($snapshot->storage_disk);

        if (! $disk->exists($snapshot->storage_path)) {
            throw new BackupException('backup_blob_missing', 'Backup archive object is missing from storage.', 404);
        }

        $stream = $disk->readStream($snapshot->storage_path);

        if (! is_resource($stream)) {
            throw new BackupException('backup_stream_failed', 'Unable to open backup archive stream.', 500);
        }

        $filename = "tally-backup-{$snapshot->company_folder_number}-{$snapshot->backup_uuid}.otbak";

        return response()->streamDownload(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $filename, [
            'Content-Type' => 'application/octet-stream',
            'X-Backup-Sha256' => (string) ($snapshot->ciphertext_sha256 ?? ''),
        ]);
    }

    /**
     * Create an expiring CA download link, send real email delivery, and record honest log status.
     *
     * @return array{backup_uuid: string, download_url: string, expires_at: string, is_encrypted: bool, key_fingerprint: string, log_id: int, status: string, email_sent: bool}
     */
    public function createCaShareLink(
        TallyBackupSnapshot $snapshot,
        string $recipientEmail,
        int $ttlHours = 24,
        ?int $adminId = null,
        string $locale = 'en',
    ): array {
        if ($snapshot->status !== 'verified') {
            throw new BackupException(
                'backup_not_verified',
                'Only verified backup snapshots can be shared with a CA.',
                422
            );
        }

        $clampedHours = max(1, min(24, $ttlHours));

        $descriptor = $this->buildSignedDownloadDescriptor($snapshot, $clampedHours * 60);

        $cleanEmail = trim($recipientEmail);

        $companyName = $snapshot->company?->name ?? 'Tally Company';

        $status = 'failed';

        $errorCode = 'missing_email';

        if (
            $cleanEmail !== ''
            && filter_var($cleanEmail, FILTER_VALIDATE_EMAIL) !== false
        ) {
            $body = implode("\n", [
                "Encrypted Tally Backup Share — {$companyName}",
                '',
                "Backup UUID: {$snapshot->backup_uuid}",
                "Company Folder: {$snapshot->company_folder_number}",
                "Snapshot Method: {$snapshot->snapshot_method}",
                "Encryption Key Fingerprint: {$snapshot->key_fingerprint}",
                "Link Expires At: {$descriptor['expires_at']}",
                '',
                "Download URL: {$descriptor['download_url']}",
                '',
                'Security Notice: This .otbak archive is AES-256-GCM encrypted. You will need the company Emergency Recovery Key to decrypt and restore it safely.',
            ]);

            try {
                Mail::to($cleanEmail)->send(new TallyNotificationMail(
                    "Encrypted Tally Backup Share — {$companyName} ({$snapshot->company_folder_number})",
                    $body
                ));

                $status = 'sent';
                $errorCode = null;
            } catch (Throwable) {
                $status = 'failed';
                $errorCode = 'mail_delivery_failed';
            }
        }

        $log = $this->communicationLogRepository->create([
            'tally_company_id' => (int) $snapshot->tally_company_id,
            'dedupe_key' => null,
            'channel' => 'email',
            'message_type' => 'backup_ca_share',
            'reference_type' => 'tally_backup_snapshot',
            'reference_id' => (int) $snapshot->id,
            'recipient_masked' => $this->maskEmail($cleanEmail),
            'locale' => $locale,
            'status' => $status,
            'error_code' => $errorCode,
            'sent_by_admin_id' => $adminId,
            'sent_at' => $status === 'sent' ? now() : null,
        ]);

        return [
            'backup_uuid' => $snapshot->backup_uuid,
            'download_url' => $descriptor['download_url'],
            'expires_at' => $descriptor['expires_at'],
            'is_encrypted' => true,
            'key_fingerprint' => $snapshot->key_fingerprint,
            'log_id' => (int) $log->id,
            'status' => $status,
            'email_sent' => $status === 'sent',
        ];
    }

    /**
     * Enforce GFS retention (7d/4w/12m + pinned) per company while never pruning the newest verified snapshot.
     *
     * @return array{pruned: int, kept: int}
     */
    public function pruneBackups(?int $companyId = null): array
    {
        $query = $this->companyRepository->getModel()->newQuery();

        if ($companyId !== null) {
            $query->where('id', $companyId);
        }

        $companies = $query->get();

        $prunedCount = 0;

        $keptCount = 0;

        foreach ($companies as $company) {
            $policy = array_merge(
                (array) config('tally-sync.default_backup_policy', []),
                is_array($company->backup_policy_json) ? $company->backup_policy_json : []
            );

            $keepDaily = max(1, (int) ($policy['keep_daily'] ?? 7));

            $keepWeekly = max(1, (int) ($policy['keep_weekly'] ?? 4));

            $keepMonthly = max(1, (int) ($policy['keep_monthly'] ?? 12));

            $snapshots = $this->snapshotRepository
                ->getModel()
                ->newQuery()
                ->where('tally_company_id', $company->id)
                ->where('status', 'verified')
                ->orderByDesc('verified_at')
                ->orderByDesc('id')
                ->get();

            if ($snapshots->isEmpty()) {
                continue;
            }

            $newestId = (int) $snapshots->first()->id;

            $tierCounts = [
                'daily' => 0,
                'weekly' => 0,
                'monthly' => 0,
            ];

            $tierLimits = [
                'daily' => $keepDaily,
                'weekly' => $keepWeekly,
                'monthly' => $keepMonthly,
            ];

            foreach ($snapshots as $snapshot) {
                $isNewest = (int) $snapshot->id === $newestId;

                if (
                    $isNewest
                    || $snapshot->is_pinned
                    || $snapshot->retention_tier === 'pinned'
                ) {
                    $keptCount++;

                    continue;
                }

                $tier = in_array($snapshot->retention_tier, ['daily', 'weekly', 'monthly'], true)
                    ? $snapshot->retention_tier
                    : 'daily';

                if ($tierCounts[$tier] < $tierLimits[$tier]) {
                    $tierCounts[$tier]++;
                    $keptCount++;

                    continue;
                }

                $this->deleteBackupBlobs($snapshot);

                $this->snapshotRepository->update([
                    'status' => 'pruned',
                ], $snapshot->id);

                $prunedCount++;
            }
        }

        return [
            'pruned' => $prunedCount,
            'kept' => $keptCount,
        ];
    }

    /**
     * Verify existence, size, and local checksum integrity across all verified cloud backup snapshots.
     *
     * @return array{checked: int, passed: int, failed: array<int, array<string, mixed>>}
     */
    public function verifyBackups(?int $companyId = null): array
    {
        $query = $this->snapshotRepository
            ->getModel()
            ->newQuery()
            ->where('status', 'verified')
            ->orderBy('id');

        if ($companyId !== null) {
            $query->where('tally_company_id', $companyId);
        }

        $snapshots = $query->get();

        $checked = 0;

        $passed = 0;

        $failed = [];

        foreach ($snapshots as $snapshot) {
            $checked++;

            $disk = Storage::disk($snapshot->storage_disk);

            if (! $disk->exists($snapshot->storage_path)) {
                $failed[] = [
                    'backup_uuid' => $snapshot->backup_uuid,
                    'reason' => 'missing_object',
                ];

                continue;
            }

            $actualSize = (int) $disk->size($snapshot->storage_path);

            if (
                (int) $snapshot->encrypted_bytes > 0
                && $actualSize !== (int) $snapshot->encrypted_bytes
            ) {
                $failed[] = [
                    'backup_uuid' => $snapshot->backup_uuid,
                    'reason' => 'size_mismatch',
                    'expected_bytes' => (int) $snapshot->encrypted_bytes,
                    'actual_bytes' => $actualSize,
                ];

                continue;
            }

            if (
                ! $this->isS3BackedDisk($snapshot->storage_disk)
                && is_string($snapshot->ciphertext_sha256)
                && $snapshot->ciphertext_sha256 !== ''
            ) {
                $stream = $disk->readStream($snapshot->storage_path);

                if (! is_resource($stream)) {
                    $failed[] = [
                        'backup_uuid' => $snapshot->backup_uuid,
                        'reason' => 'unreadable_stream',
                    ];

                    continue;
                }

                $hashCtx = hash_init('sha256');

                try {
                    while (! feof($stream)) {
                        $buf = fread($stream, self::STREAM_BUFFER_BYTES);

                        if (
                            $buf !== false
                            && $buf !== ''
                        ) {
                            hash_update($hashCtx, $buf);
                        }
                    }
                } finally {
                    fclose($stream);
                }

                $actualHash = hash_final($hashCtx);

                if (! hash_equals($snapshot->ciphertext_sha256, $actualHash)) {
                    $failed[] = [
                        'backup_uuid' => $snapshot->backup_uuid,
                        'reason' => 'checksum_mismatch',
                    ];

                    continue;
                }
            }

            $this->snapshotRepository->update([
                'last_integrity_check_at' => now(),
            ], $snapshot->id);

            $passed++;
        }

        return [
            'checked' => $checked,
            'passed' => $passed,
            'failed' => $failed,
        ];
    }

    /**
     * Safely purge all cloud backup blobs and snapshot rows before removing a Tally company.
     *
     * @return array{deleted_blobs: int, purged_snapshots: int}
     */
    public function purgeCompanyWithBackups(TallyCompany $company): array
    {
        $snapshots = $this->snapshotRepository
            ->getModel()
            ->newQuery()
            ->where('tally_company_id', $company->id)
            ->get();

        $deletedBlobs = 0;

        foreach ($snapshots as $snapshot) {
            if ($this->deleteBackupBlobs($snapshot)) {
                $deletedBlobs++;
            }
        }

        $purgedSnapshots = $snapshots->count();

        DB::transaction(function () use ($company): void {
            DB::table('tally_backup_snapshots')
                ->where('tally_company_id', $company->id)
                ->update([
                    'status' => 'pruned',
                    'updated_at' => now(),
                ]);

            DB::table('tally_backup_snapshots')
                ->where('tally_company_id', $company->id)
                ->delete();

            $company->delete();
        });

        return [
            'deleted_blobs' => $deletedBlobs,
            'purged_snapshots' => $purgedSnapshots,
        ];
    }

    /**
     * Resolve a backup snapshot and verify the authenticated agent owns its parent company.
     */
    protected function resolveOwnedSnapshot(TallyAgent $agent, string $backupUuid): TallyBackupSnapshot
    {
        $snapshot = $this->findByUuid($backupUuid);

        if (! $snapshot instanceof TallyBackupSnapshot) {
            throw new BackupException('backup_not_found', 'Backup snapshot not found.', 404);
        }

        $company = $this->companyRepository->findForAgent((int) $snapshot->tally_company_id, (int) $agent->id);

        if (! $company) {
            throw new BackupException(
                'company_forbidden',
                trans('tally_sync::app.api.company-forbidden'),
                403
            );
        }

        return $snapshot;
    }

    /**
     * Find a backup snapshot by its canonical UUID.
     */
    protected function findByUuid(string $backupUuid): ?TallyBackupSnapshot
    {
        $record = $this->snapshotRepository
            ->getModel()
            ->newQuery()
            ->where('backup_uuid', strtolower(trim($backupUuid)))
            ->first();

        return $record instanceof TallyBackupSnapshot ? $record : null;
    }

    /**
     * Assemble relay chunks sequentially via stream_copy_to_stream and verify final SHA-256.
     *
     * @return array{bytes: int, sha256: string}
     */
    protected function assembleRelayChunks(TallyBackupSnapshot $snapshot, string $expectedSha256): array
    {
        $uploadedChunks = $this->normalizedUploadedChunks($snapshot);

        $expectedIndices = range(0, (int) $snapshot->total_chunks - 1);

        if ($uploadedChunks !== $expectedIndices) {
            throw new BackupException(
                'incomplete_chunks',
                'Cannot complete backup until all relay chunks are uploaded.',
                422
            );
        }

        $disk = Storage::disk($snapshot->storage_disk);

        $tempPath = tempnam(sys_get_temp_dir(), 'otbak_final_');

        if ($tempPath === false) {
            throw new BackupException('temp_file_failed', 'Unable to allocate assembly temp file.', 500);
        }

        $destHandle = fopen($tempPath, 'wb');

        if ($destHandle === false) {
            @unlink($tempPath);

            throw new BackupException('temp_file_failed', 'Unable to open assembly temp file.', 500);
        }

        $totalBytes = 0;

        try {
            foreach ($expectedIndices as $index) {
                $chunkPath = $this->chunkPath($snapshot, $index);

                if (! $disk->exists($chunkPath)) {
                    throw new BackupException('missing_chunk_file', "Relay chunk {$index} is missing from storage.", 422);
                }

                $chunkStream = $disk->readStream($chunkPath);

                if (! is_resource($chunkStream)) {
                    throw new BackupException('chunk_read_failed', "Failed to stream relay chunk {$index}.", 500);
                }

                try {
                    $copied = stream_copy_to_stream($chunkStream, $destHandle);

                    if ($copied === false) {
                        throw new BackupException('chunk_copy_failed', "Failed to assemble relay chunk {$index}.", 500);
                    }

                    $totalBytes += $copied;
                } finally {
                    fclose($chunkStream);
                }
            }

            fclose($destHandle);

            $actualSha256 = (string) hash_file('sha256', $tempPath);

            if (! hash_equals($expectedSha256, $actualSha256)) {
                $this->snapshotRepository->update(['status' => 'failed'], $snapshot->id);

                throw new BackupException(
                    'ciphertext_sha256_mismatch',
                    'Assembled archive SHA-256 digest does not match ciphertext_sha256.',
                    422
                );
            }

            $readFinal = fopen($tempPath, 'rb');

            if ($readFinal === false) {
                throw new BackupException('assembly_store_failed', 'Failed to reopen assembled archive.', 500);
            }

            try {
                $disk->writeStream($snapshot->storage_path, $readFinal);
            } finally {
                fclose($readFinal);
            }

            foreach ($expectedIndices as $index) {
                $disk->delete($this->chunkPath($snapshot, $index));
            }
        } catch (Throwable $exception) {
            if (is_resource($destHandle)) {
                fclose($destHandle);
            }

            throw $exception;
        } finally {
            @unlink($tempPath);
        }

        return [
            'bytes' => $totalBytes,
            'sha256' => $actualSha256,
        ];
    }

    /**
     * Classify a newly verified backup snapshot into daily, weekly, monthly, or pinned GFS tier.
     */
    protected function classifyRetentionTier(TallyBackupSnapshot $snapshot): string
    {
        if ($snapshot->is_pinned) {
            return 'pinned';
        }

        $istNow = Carbon::now('Asia/Kolkata');

        $monthStart = $istNow->copy()->startOfMonth()->utc();

        $hasMonthly = $this->snapshotRepository
            ->getModel()
            ->newQuery()
            ->where('tally_company_id', $snapshot->tally_company_id)
            ->where('status', 'verified')
            ->where('retention_tier', 'monthly')
            ->where('verified_at', '>=', $monthStart)
            ->exists();

        if (
            $istNow->day === 1
            || ! $hasMonthly
        ) {
            return 'monthly';
        }

        $weekStart = $istNow->copy()->startOfWeek(Carbon::SUNDAY)->utc();

        $hasWeekly = $this->snapshotRepository
            ->getModel()
            ->newQuery()
            ->where('tally_company_id', $snapshot->tally_company_id)
            ->where('status', 'verified')
            ->where('retention_tier', 'weekly')
            ->where('verified_at', '>=', $weekStart)
            ->exists();

        if (
            $istNow->isSunday()
            || ! $hasWeekly
        ) {
            return 'weekly';
        }

        return 'daily';
    }

    /**
     * Build a download descriptor using S3 presigned URLs or Laravel temporary signed routes.
     *
     * @return array{backup_uuid: string, download_url: string, expires_at: string, ciphertext_sha256: string, key_fingerprint: string}
     */
    protected function buildSignedDownloadDescriptor(TallyBackupSnapshot $snapshot, int $ttlMinutes): array
    {
        $expiresAt = now()->addMinutes($ttlMinutes);

        if ($this->isS3BackedDisk($snapshot->storage_disk)) {
            $client = $this->createS3Client($snapshot->storage_disk);

            $bucket = (string) config("filesystems.disks.{$snapshot->storage_disk}.bucket");

            $command = $client->getCommand('GetObject', [
                'Bucket' => $bucket,
                'Key' => $snapshot->storage_path,
            ]);

            $presigned = $client->createPresignedRequest($command, "+{$ttlMinutes} minutes");

            $downloadUrl = (string) $presigned->getUri();
        } else {
            $downloadUrl = URL::temporarySignedRoute(
                'tally_sync.api.backups.download',
                $expiresAt,
                ['uuid' => $snapshot->backup_uuid]
            );
        }

        return [
            'backup_uuid' => $snapshot->backup_uuid,
            'download_url' => $downloadUrl,
            'expires_at' => $expiresAt->toIso8601String(),
            'ciphertext_sha256' => (string) ($snapshot->ciphertext_sha256 ?? ''),
            'key_fingerprint' => $snapshot->key_fingerprint,
        ];
    }

    /**
     * Delete the main archive object and any staged relay chunks for a snapshot.
     */
    protected function deleteBackupBlobs(TallyBackupSnapshot $snapshot): bool
    {
        $disk = Storage::disk($snapshot->storage_disk);

        $deletedAny = false;

        if ($disk->exists($snapshot->storage_path)) {
            $disk->delete($snapshot->storage_path);
            $deletedAny = true;
        }

        $totalChunks = max(0, (int) $snapshot->total_chunks);

        for ($index = 0; $index < $totalChunks; $index++) {
            $chunkFile = $this->chunkPath($snapshot, $index);

            if ($disk->exists($chunkFile)) {
                $disk->delete($chunkFile);
                $deletedAny = true;
            }
        }

        return $deletedAny;
    }

    /**
     * Determine whether a configured Laravel filesystem disk uses the S3 or R2 driver.
     */
    protected function isS3BackedDisk(string $disk): bool
    {
        return (string) config("filesystems.disks.{$disk}.driver") === 's3';
    }

    /**
     * Instantiate an AWS S3 client for the configured private S3 or R2 backup disk.
     */
    protected function createS3Client(string $disk): S3Client
    {
        $diskConfig = (array) config("filesystems.disks.{$disk}", []);

        $clientConfig = [
            'version' => 'latest',
            'region' => (string) ($diskConfig['region'] ?? 'auto'),
            'credentials' => [
                'key' => (string) ($diskConfig['key'] ?? ''),
                'secret' => (string) ($diskConfig['secret'] ?? ''),
            ],
            'use_path_style_endpoint' => (bool) ($diskConfig['use_path_style_endpoint'] ?? false),
            'request_checksum_calculation' => (string) ($diskConfig['request_checksum_calculation'] ?? 'when_required'),
            'response_checksum_validation' => (string) ($diskConfig['response_checksum_validation'] ?? 'when_required'),
        ];

        if (
            isset($diskConfig['endpoint'])
            && is_string($diskConfig['endpoint'])
            && $diskConfig['endpoint'] !== ''
        ) {
            $clientConfig['endpoint'] = $diskConfig['endpoint'];
        }

        return new S3Client($clientConfig);
    }

    /**
     * Initiate an S3 or R2 multipart upload and return the provider upload identifier.
     */
    protected function startS3MultipartUpload(string $disk, string $storagePath): string
    {
        $client = $this->createS3Client($disk);

        $bucket = (string) config("filesystems.disks.{$disk}.bucket");

        $result = $client->createMultipartUpload([
            'Bucket' => $bucket,
            'Key' => $storagePath,
            'ContentType' => 'application/octet-stream',
        ]);

        return (string) $result->get('UploadId');
    }

    /**
     * Generate 15-minute presigned UploadPart URLs for all unuploaded parts of a multipart snapshot.
     *
     * @param  array<int, int>  $uploadedChunks
     * @return array<int, array{part_number: int, url: string}>
     */
    protected function generatePresignedPartUrls(TallyBackupSnapshot $snapshot, array $uploadedChunks): array
    {
        if (
            ! is_string($snapshot->multipart_upload_id)
            || $snapshot->multipart_upload_id === ''
        ) {
            return [];
        }

        $client = $this->createS3Client($snapshot->storage_disk);

        $bucket = (string) config("filesystems.disks.{$snapshot->storage_disk}.bucket");

        $urls = [];

        $totalChunks = (int) $snapshot->total_chunks;

        for ($index = 0; $index < $totalChunks; $index++) {
            if (in_array($index, $uploadedChunks, true)) {
                continue;
            }

            $partNumber = $index + 1;

            $command = $client->getCommand('UploadPart', [
                'Bucket' => $bucket,
                'Key' => $snapshot->storage_path,
                'UploadId' => $snapshot->multipart_upload_id,
                'PartNumber' => $partNumber,
            ]);

            $presigned = $client->createPresignedRequest($command, '+15 minutes');

            $urls[] = [
                'part_number' => $partNumber,
                'url' => (string) $presigned->getUri(),
            ];
        }

        return $urls;
    }

    /**
     * Complete an S3 or R2 multipart upload and return the verified stored object size in bytes.
     *
     * @param  array<int, array<string, mixed>>  $parts
     */
    protected function completeS3MultipartUpload(TallyBackupSnapshot $snapshot, array $parts): int
    {
        if ($parts === []) {
            throw new BackupException(
                'multipart_parts_required',
                'Completed part numbers and ETags are required for presigned multipart completion.',
                422
            );
        }

        $client = $this->createS3Client($snapshot->storage_disk);

        $bucket = (string) config("filesystems.disks.{$snapshot->storage_disk}.bucket");

        $formattedParts = [];

        foreach ($parts as $part) {
            $formattedParts[] = [
                'PartNumber' => (int) $part['part_number'],
                'ETag' => (string) $part['etag'],
            ];
        }

        usort($formattedParts, static fn (array $a, array $b): int => $a['PartNumber'] <=> $b['PartNumber']);

        $client->completeMultipartUpload([
            'Bucket' => $bucket,
            'Key' => $snapshot->storage_path,
            'UploadId' => (string) $snapshot->multipart_upload_id,
            'MultipartUpload' => [
                'Parts' => $formattedParts,
            ],
        ]);

        $head = $client->headObject([
            'Bucket' => $bucket,
            'Key' => $snapshot->storage_path,
        ]);

        return (int) $head->get('ContentLength');
    }

    /**
     * Resolve the storage path for a single relay chunk file.
     */
    protected function chunkPath(TallyBackupSnapshot $snapshot, int $chunkIndex): string
    {
        $prefix = trim((string) config('tally-sync.backup_prefix', 'tally-backups'), '/');

        return "{$prefix}/company-{$snapshot->tally_company_id}/chunks/{$snapshot->backup_uuid}/{$chunkIndex}.part";
    }

    /**
     * Return a sorted unique list of integer uploaded chunk indices for a snapshot.
     *
     * @return array<int, int>
     */
    protected function normalizedUploadedChunks(TallyBackupSnapshot $snapshot): array
    {
        $raw = is_array($snapshot->uploaded_chunks_json) ? $snapshot->uploaded_chunks_json : [];

        $ints = array_values(array_unique(array_map('intval', $raw)));

        sort($ints);

        return $ints;
    }

    /**
     * Mask an email address for PII-safe logging inside tally_communication_logs.
     */
    protected function maskEmail(string $email): string
    {
        $trimmed = trim($email);

        $parts = explode('@', $trimmed, 2);

        if (count($parts) !== 2) {
            return '***';
        }

        $local = $parts[0];

        $maskedLocal = strlen($local) <= 2
            ? str_repeat('*', strlen($local))
            : substr($local, 0, 2).str_repeat('*', max(2, strlen($local) - 2));

        return "{$maskedLocal}@{$parts[1]}";
    }
}
