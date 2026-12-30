<?php

namespace OpenTally\BagistoTallySync\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use OpenTally\BagistoTallySync\Contracts\TallyCompany as TallyCompanyContract;
use OpenTally\BagistoTallySync\Models\Concerns\NormalizesEmptyStrings;
use RuntimeException;

class TallyCompany extends Model implements TallyCompanyContract
{
    use NormalizesEmptyStrings;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'tally_companies';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'tally_agent_id',
        'identity_hash',
        'company_guid',
        'company_number',
        'name',
        'formal_name',
        'gstin',
        'state_name',
        'books_from',
        'starting_from',
        'ending_at',
        'last_voucher_date',
        'min_writable_date',
        'is_edit_log_enabled',
        'is_sandbox',
        'auto_sync_stock',
        'auto_sync_hsn_gst',
        'auto_sync_price',
        'sync_enabled',
        'last_master_alter_id',
        'last_voucher_alter_id',
        'last_synced_at',
        'last_reconciled_at',
        'backup_requested_at',
        'report_refresh_requested_at',
        'units_json',
        'voucher_numbering_json',
        'write_policy_json',
        'backup_policy_json',
        'settings_json',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'books_from' => 'date:Y-m-d',
        'starting_from' => 'date:Y-m-d',
        'ending_at' => 'date:Y-m-d',
        'last_voucher_date' => 'date:Y-m-d',
        'min_writable_date' => 'date:Y-m-d',
        'is_edit_log_enabled' => 'boolean',
        'is_sandbox' => 'boolean',
        'auto_sync_stock' => 'boolean',
        'auto_sync_hsn_gst' => 'boolean',
        'auto_sync_price' => 'boolean',
        'sync_enabled' => 'boolean',
        'last_master_alter_id' => 'integer',
        'last_voucher_alter_id' => 'integer',
        'last_synced_at' => 'datetime',
        'last_reconciled_at' => 'datetime',
        'backup_requested_at' => 'datetime',
        'report_refresh_requested_at' => 'datetime',
        'units_json' => 'array',
        'voucher_numbering_json' => 'array',
        'write_policy_json' => 'array',
        'backup_policy_json' => 'array',
        'settings_json' => 'array',
    ];

    /**
     * Agent syncing this Tally company.
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(TallyAgentProxy::modelClass(), 'tally_agent_id');
    }

    /**
     * Backup snapshots associated with this company.
     */
    public function backupSnapshots(): HasMany
    {
        return $this->hasMany(TallyBackupSnapshotProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Admin access assignments for this company.
     */
    public function userAccess(): HasMany
    {
        return $this->hasMany(TallyCompanyUserAccessProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Stock items mirrored for this company.
     */
    public function stockItems(): HasMany
    {
        return $this->hasMany(TallyStockItemProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Ledgers mirrored for this company.
     */
    public function ledgers(): HasMany
    {
        return $this->hasMany(TallyLedgerProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Vouchers mirrored for this company.
     */
    public function vouchers(): HasMany
    {
        return $this->hasMany(TallyVoucherProxy::modelClass(), 'tally_company_id');
    }

    /**
     * Resolve the effective accounting book mode ('gst' or 'non_gst') for this company.
     */
    public function bookMode(): string
    {
        $settings = is_array($this->settings_json) ? $this->settings_json : [];

        $configured = strtolower(trim((string) ($settings['book_mode'] ?? 'auto')));

        if (
            $configured === 'gst'
            || $configured === 'non_gst'
        ) {
            return $configured;
        }

        return trim((string) $this->gstin) !== '' ? 'gst' : 'non_gst';
    }

    /**
     * Determine whether this company operates as a Non-GST accounting book.
     */
    public function isNonGstBook(): bool
    {
        return $this->bookMode() === 'non_gst';
    }

    /**
     * Return the connected Tally XML HTTP port stored by the connector, if available.
     */
    public function sourcePort(): ?int
    {
        $settings = is_array($this->settings_json) ? $this->settings_json : [];

        $rawPort = $settings['source_port'] ?? null;

        if (
            is_numeric($rawPort)
            && (int) $rawPort >= 1
            && (int) $rawPort <= 65535
        ) {
            return (int) $rawPort;
        }

        return null;
    }

    /**
     * Return the optional Tally instance source label stored by the connector, if available.
     */
    public function sourceLabel(): ?string
    {
        $settings = is_array($this->settings_json) ? $this->settings_json : [];

        $rawLabel = $settings['source_label'] ?? null;

        if (! is_string($rawLabel)) {
            return null;
        }

        $trimmed = trim($rawLabel);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Prevent deleting a company while verified backup blobs still exist.
     */
    protected static function booted(): void
    {
        static::deleting(function (self $company): void {
            if ($company->backupSnapshots()->where('status', 'verified')->exists()) {
                throw new RuntimeException('Cannot delete a Tally company while verified backup snapshots exist.');
            }
        });
    }

    /**
     * Preserve empty strings on non-nullable identity fields.
     *
     * @return array<int, string>
     */
    protected function preserveEmptyStringAttributes(): array
    {
        return ['company_number'];
    }
}
