<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OpenTally\BagistoTallySync\Contracts\TallyBackupSnapshot as TallyBackupSnapshotContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;
use Webkul\User\Models\AdminProxy;

class TallyBackupSnapshot extends Model implements TallyBackupSnapshotContract
{
    use NormalizesEmptyStrings;

    /**
     * Snapshot status while encrypted backup chunks are uploading.
     *
     * @var string
     */
    public const STATUS_UPLOADING = 'uploading';

    /**
     * Snapshot status while the uploaded backup archive is being assembled and verified.
     *
     * @var string
     */
    public const STATUS_VERIFYING = 'verifying';

    /**
     * Snapshot status once the backup archive passes integrity verification.
     *
     * @var string
     */
    public const STATUS_VERIFIED = 'verified';

    /**
     * Snapshot status when backup completion or verification fails.
     *
     * @var string
     */
    public const STATUS_FAILED = 'failed';

    /**
     * Snapshot status after retention pruning deletes the backup archive.
     *
     * @var string
     */
    public const STATUS_PRUNED = 'pruned';

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_backup_snapshots';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'tally_company_id',
        'tally_agent_id',
        'backup_uuid',
        'status',
        'snapshot_method',
        'retention_tier',
        'is_pinned',
        'pin_label',
        'storage_disk',
        'storage_path',
        'upload_mode',
        'multipart_upload_id',
        'chunk_size_bytes',
        'total_chunks',
        'uploaded_chunks_json',
        'uncompressed_bytes',
        'encrypted_bytes',
        'file_count',
        'alt_mst_id',
        'alt_vch_id',
        'tally_version',
        'company_folder_number',
        'encryption_alg',
        'kdf_alg',
        'key_fingerprint',
        'ciphertext_sha256',
        'manifest_json',
        'verified_at',
        'last_integrity_check_at',
        'created_by_admin_id',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'is_pinned' => 'boolean',
        'chunk_size_bytes' => 'integer',
        'total_chunks' => 'integer',
        'uploaded_chunks_json' => 'array',
        'uncompressed_bytes' => 'integer',
        'encrypted_bytes' => 'integer',
        'file_count' => 'integer',
        'alt_mst_id' => 'integer',
        'alt_vch_id' => 'integer',
        'manifest_json' => 'array',
        'verified_at' => 'datetime',
        'last_integrity_check_at' => 'datetime',
    ];

    /**
     * Company owning this encrypted backup snapshot.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(TallyCompanyProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Agent that captured and uploaded this backup snapshot.
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(TallyAgentProxy::modelClass(), 'tally_agent_id');
    }

    /**
     * Admin who triggered this backup snapshot, if manual.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(AdminProxy::modelClass(), 'created_by_admin_id');
    }
}
