<?php

namespace OpenTally\BagistoTallySync\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenTally\BagistoTallySync\Events\TallyOutboxAcknowledged;
use OpenTally\BagistoTallySync\Exceptions\OutboxValidationException;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use OpenTally\BagistoTallySync\Models\TallyOutboxJob;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use OpenTally\BagistoTallySync\Models\TallyWriteAuditLog;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyUserAccessRepository;
use OpenTally\BagistoTallySync\Repositories\TallyOutboxJobRepository;
use OpenTally\BagistoTallySync\Repositories\TallyWriteAuditLogRepository;
use OpenTally\BagistoTallySync\Support\GstValidator;
use OpenTally\BagistoTallySync\Support\InputNormalizer;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;
use OpenTally\BagistoTallySync\Support\SignPresenter;
use Webkul\User\Models\AdminProxy;

class OutboxWriteService
{
    /**
     * All 14 Livekeeping-parity voucher entity types supported by the write engine.
     *
     * @var array<int, string>
     */
    public const VOUCHER_ENTITY_TYPES = [
        'sales',
        'quotation',
        'sales_order',
        'delivery_note',
        'credit_note',
        'receipt',
        'purchase',
        'purchase_order',
        'receipt_note',
        'debit_note',
        'payment',
        'contra',
        'journal',
        'stock_journal',
    ];

    /**
     * All allowed outbox entity types across vouchers, safe cancellations, and masters.
     *
     * @var array<int, string>
     */
    public const ALLOWED_ENTITY_TYPES = [
        'sales',
        'quotation',
        'sales_order',
        'delivery_note',
        'credit_note',
        'receipt',
        'purchase',
        'purchase_order',
        'receipt_note',
        'debit_note',
        'payment',
        'contra',
        'journal',
        'stock_journal',
        'voucher_cancel',
        'ledger',
        'stock_item',
    ];

    /**
     * Allowed terminal and retryable status values accepted on outbox ACK.
     *
     * @var array<int, string>
     */
    public const ALLOWED_ACK_STATUSES = [
        'confirmed',
        'mismatch',
        'posted_unverified',
        'waiting_dependency',
        'failed',
        'dead_letter',
    ];

    /**
     * Default lease duration in seconds for leased outbox jobs.
     *
     * @var int
     */
    public const LEASE_DURATION_SECONDS = 120;

    /**
     * Create a new service instance.
     */
    public function __construct(
        protected TallyOutboxJobRepository $outboxJobRepository,
        protected TallyWriteAuditLogRepository $auditLogRepository,
        protected TallyCompanyRepository $companyRepository,
        protected TallyCompanyUserAccessRepository $userAccessRepository,
    ) {}

    /**
     * Validate a draft payload and compute its Dr/Cr accounting impact preview without queueing.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function previewAccountingImpact(
        TallyCompany $company,
        string $entityType,
        array $payload,
        ?int $adminId = null,
    ): array {
        $validated = $this->runPreflightChecks($company, $entityType, $payload, $adminId);

        $debitLines = [];

        $creditLines = [];

        foreach ($validated['normalized_entries'] as $entry) {
            $presentation = [
                'ledger_guid' => $entry['ledger_guid'],
                'ledger_name' => $entry['ledger_name'],
                'is_party_ledger' => $entry['is_party_ledger'],
                'signed_amount_paise' => $entry['signed_amount_paise'],
                'amount_decimal' => SignPresenter::absoluteDecimal($entry['signed_amount_paise']),
                'display' => SignPresenter::presentFromPaise($entry['signed_amount_paise']),
                'polarity' => SignPresenter::polarity($entry['signed_amount_paise']),
            ];

            if ($entry['signed_amount_paise'] < 0) {
                $debitLines[] = $presentation;
            } else {
                $creditLines[] = $presentation;
            }
        }

        return [
            'entity_type' => $entityType,
            'action' => $validated['tally_action'],
            'posting_mode' => $validated['posting_mode'],
            'is_optional' => $validated['posting_mode'] === 'optional',
            'voucher_date' => $validated['voucher_date'],
            'gst_mode' => $validated['gst_mode'],
            'requires_approval' => $validated['requires_approval'],
            'is_balanced' => $validated['net_sum_paise'] === 0,
            'total_debit_paise' => $validated['total_debit_paise'],
            'total_credit_paise' => $validated['total_credit_paise'],
            'net_sum_paise' => $validated['net_sum_paise'],
            'total_amount_paise' => $validated['total_amount_paise'],
            'debit_lines' => $debitLines,
            'credit_lines' => $creditLines,
        ];
    }

    /**
     * Validate all 10-layer anti-corruption checks and enqueue an idempotent outbox job.
     *
     * @param  array<string, mixed>  $payload
     */
    public function enqueue(
        TallyCompany $company,
        string $entityType,
        array $payload,
        ?int $createdByAdminId = null,
        ?string $idempotencyKey = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
    ): TallyOutboxJob {
        $resolvedKey = InputNormalizer::nullableString($idempotencyKey, 128)
            ?? 'ot-idemp-'.strtolower((string) Str::ulid());

        $existing = $this->outboxJobRepository
            ->getModel()
            ->newQuery()
            ->where('idempotency_key', $resolvedKey)
            ->first();

        if ($existing instanceof TallyOutboxJob) {
            return $existing;
        }

        $validated = $this->runPreflightChecks($company, $entityType, $payload, $createdByAdminId);

        $remoteId = InputNormalizer::nullableString($payload['remote_id'] ?? null, 128)
            ?? sprintf('ot-%d-%s-%s', $company->id, $entityType, strtolower((string) Str::ulid()));

        $sanitizedPayload = $payload;
        $sanitizedPayload['tally_action'] = $validated['tally_action'];
        $sanitizedPayload['action'] = $validated['tally_action'];
        $sanitizedPayload['is_optional'] = $validated['posting_mode'] === 'optional';
        $sanitizedPayload['remote_id'] = $remoteId;
        $sanitizedPayload['gst_mode'] = $validated['gst_mode'];

        if ($validated['voucher_date'] !== null) {
            $sanitizedPayload['voucher_date'] = $validated['voucher_date'];
        }

        if ($validated['normalized_entries'] !== []) {
            $sanitizedPayload['ledger_entries'] = $validated['normalized_entries'];
        }

        $initialStatus = $validated['requires_approval'] ? 'awaiting_approval' : 'pending';

        $job = $this->outboxJobRepository->create([
            'tally_company_id' => $company->id,
            'idempotency_key' => $resolvedKey,
            'remote_id' => $remoteId,
            'entity_type' => $entityType,
            'posting_mode' => $validated['posting_mode'],
            'voucher_date' => $validated['voucher_date'],
            'source_type' => InputNormalizer::nullableString($sourceType, 64),
            'source_id' => $sourceId,
            'payload_json' => $sanitizedPayload,
            'status' => $initialStatus,
            'attempts' => 0,
            'max_attempts' => max(1, (int) ($payload['max_attempts'] ?? 5)),
            'created_by_admin_id' => $createdByAdminId,
        ]);

        return $job;
    }

    /**
     * Enqueue a safe full-body ACTION="Cancel" reversal job for an existing synced voucher.
     */
    public function enqueueCancel(
        TallyCompany $company,
        TallyVoucher $voucher,
        int $adminId,
        bool $isSuperAdmin = false,
        ?string $reason = null,
    ): TallyOutboxJob {
        if ((int) $voucher->tally_company_id !== (int) $company->id) {
            throw new OutboxValidationException(
                'company_mismatch',
                'Voucher does not belong to the specified Tally company.',
                403
            );
        }

        if ($voucher->is_cancelled) {
            throw new OutboxValidationException(
                'already_cancelled',
                'Voucher is already marked cancelled in Tally.',
                422
            );
        }

        $policy = $this->resolveWritePolicy($company);

        $auditLog = $this->findOriginalAuditLog($company->id, $voucher);

        $isExternalVoucher = $auditLog === null
            && InputNormalizer::nullableString($voucher->remote_id) === null;

        if (
            $isExternalVoucher
            && (
                ! (bool) ($policy['allow_cancel_external_vouchers'] ?? false)
                || ! $isSuperAdmin
            )
        ) {
            throw new OutboxValidationException(
                'cancel_external_forbidden',
                'Cancelling externally created Tally vouchers requires Super Admin authorization and explicit company policy opt-in.',
                403
            );
        }

        $originalRequestXml = null;

        if ($auditLog instanceof TallyWriteAuditLog) {
            $originalRequestXml = Crypt::decryptString($auditLog->request_xml_encrypted);
        }

        $voucherDate = $voucher->voucher_date?->format('Y-m-d');

        $payload = [
            'tally_action' => 'Cancel',
            'target_tally_guid' => $voucher->tally_guid,
            'target_master_id' => $voucher->master_id,
            'voucher_type' => $voucher->voucher_type,
            'voucher_number' => $voucher->voucher_number,
            'voucher_date' => $voucherDate,
            'party_name' => $voucher->party_name,
            'total_amount_paise' => PaiseFormatter::fromDecimal((string) $voucher->total_amount),
            'reason' => InputNormalizer::nullableString($reason, 500),
            'original_audit_log_id' => $auditLog?->id,
            'original_request_xml' => $originalRequestXml,
            'remote_id' => $voucher->remote_id ?? sprintf('ot-cancel-%d-%s', $company->id, strtolower((string) Str::ulid())),
        ];

        return $this->enqueue(
            $company,
            'voucher_cancel',
            $payload,
            $adminId,
            sprintf('cancel-%d-%s', $company->id, $voucher->tally_guid),
            'tally_voucher',
            (int) $voucher->id,
        );
    }

    /**
     * Approve an awaiting-approval outbox job while enforcing Maker-Checker anti-self-approval.
     */
    public function approve(TallyOutboxJob $job, int $approverAdminId): TallyOutboxJob
    {
        if ($job->status !== 'awaiting_approval') {
            throw new OutboxValidationException(
                'invalid_job_state',
                'Only jobs awaiting approval can be approved.',
                422
            );
        }

        $isPrivilegedApprover = $this->isSuperAdminOrCompanyOwner((int) $job->tally_company_id, $approverAdminId);

        if (
            ! $isPrivilegedApprover
            && ! $this->hasApprovalPermission((int) $job->tally_company_id, $approverAdminId)
        ) {
            throw new OutboxValidationException(
                'approval_permission_denied',
                'You do not have permission to approve outbox vouchers for this company.',
                403
            );
        }

        if (
            ! $isPrivilegedApprover
            && $job->created_by_admin_id !== null
            && (int) $job->created_by_admin_id === $approverAdminId
        ) {
            throw new OutboxValidationException(
                'self_approval_forbidden',
                'Makers cannot self-approve their own restricted vouchers.',
                403
            );
        }

        $updated = $this->outboxJobRepository->update([
            'status' => 'pending',
            'approved_by_admin_id' => $approverAdminId,
            'approved_at' => now(),
        ], $job->id);

        return $updated;
    }

    /**
     * Reject an awaiting-approval outbox job with a mandatory audit reason.
     */
    public function reject(TallyOutboxJob $job, int $rejectorAdminId, string $reason): TallyOutboxJob
    {
        if ($job->status !== 'awaiting_approval') {
            throw new OutboxValidationException(
                'invalid_job_state',
                'Only jobs awaiting approval can be rejected.',
                422
            );
        }

        $cleanReason = InputNormalizer::nullableString($reason, 1000);

        if ($cleanReason === null) {
            throw new OutboxValidationException(
                'rejection_reason_required',
                'A rejection reason is required.',
                422
            );
        }

        $updated = $this->outboxJobRepository->update([
            'status' => 'rejected',
            'rejected_by_admin_id' => $rejectorAdminId,
            'rejection_reason' => $cleanReason,
        ], $job->id);

        return $updated;
    }

    /**
     * Atomically transition expired leased jobs strictly into verifying status, never pending.
     */
    public function transitionExpiredLeases(?int $companyId = null): int
    {
        $query = DB::table('tally_outbox_jobs')
            ->where('status', 'leased')
            ->whereNotNull('leased_until')
            ->where('leased_until', '<', now());

        if ($companyId !== null) {
            $query->where('tally_company_id', $companyId);
        }

        return $query->update([
            'status' => 'verifying',
            'lease_token' => null,
            'leased_by_agent_id' => null,
            'leased_until' => null,
            'updated_at' => now(),
        ]);
    }

    /**
     * Recover expired leases into verifying and atomically lease eligible jobs for an agent.
     *
     * @return array<int, array<string, mixed>>
     */
    public function leaseJobs(TallyAgent $agent, ?int $companyId = null, int $limit = 10): array
    {
        $resolvedLimit = max(1, min(50, $limit));

        if ($companyId !== null) {
            $company = $this->companyRepository->findForAgent($companyId, (int) $agent->id);

            if (! $company) {
                throw new OutboxValidationException(
                    'company_forbidden',
                    trans('tally_sync::app.api.company-forbidden'),
                    403
                );
            }

            $companiesById = [(int) $company->id => $company];
        } else {
            $companiesById = $this->companyRepository
                ->listForAgent((int) $agent->id)
                ->keyBy('id')
                ->all();
        }

        if ($companiesById === []) {
            return [];
        }

        $companyIds = array_map('intval', array_keys($companiesById));

        return DB::transaction(function () use ($agent, $companyIds, $companiesById, $resolvedLimit): array {
            $now = now();

            DB::table('tally_outbox_jobs')
                ->whereIn('tally_company_id', $companyIds)
                ->where('status', 'leased')
                ->whereNotNull('leased_until')
                ->where('leased_until', '<', $now)
                ->update([
                    'status' => 'verifying',
                    'lease_token' => null,
                    'leased_by_agent_id' => null,
                    'leased_until' => null,
                    'updated_at' => $now,
                ]);

            $candidates = $this->outboxJobRepository
                ->getModel()
                ->newQuery()
                ->whereIn('tally_company_id', $companyIds)
                ->whereIn('status', ['verifying', 'pending'])
                ->whereColumn('attempts', '<', 'max_attempts')
                ->orderByRaw("CASE WHEN status = 'verifying' THEN 0 ELSE 1 END ASC")
                ->orderBy('id')
                ->limit($resolvedLimit)
                ->lockForUpdate()
                ->get();

            $leasedUntil = $now->copy()->addSeconds(self::LEASE_DURATION_SECONDS);

            $leasedJobs = [];

            foreach ($candidates as $job) {
                $mustVerify = $job->status === 'verifying'
                    || (int) $job->attempts > 0;

                $leaseToken = bin2hex(random_bytes(32));

                $job->forceFill([
                    'status' => 'leased',
                    'lease_token' => $leaseToken,
                    'leased_by_agent_id' => (int) $agent->id,
                    'leased_until' => $leasedUntil,
                    'attempts' => (int) $job->attempts + 1,
                ])->save();

                $company = $companiesById[(int) $job->tally_company_id] ?? null;

                $leasedJobs[] = [
                    'job_id' => (int) $job->id,
                    'tally_company_id' => (int) $job->tally_company_id,
                    'identity_hash' => $company?->identity_hash ?? '',
                    'idempotency_key' => $job->idempotency_key,
                    'remote_id' => $job->remote_id ?? '',
                    'entity_type' => $job->entity_type,
                    'posting_mode' => $job->posting_mode,
                    'voucher_date' => $job->voucher_date?->format('Y-m-d'),
                    'lease_token' => $leaseToken,
                    'leased_until' => $leasedUntil->toIso8601String(),
                    'must_verify' => $mustVerify,
                    'payload' => $job->payload_json,
                ];
            }

            return $leasedJobs;
        });
    }

    /**
     * Acknowledge a leased outbox job, persist an immutable encrypted XML audit log, and dispatch event.
     *
     * @param  array<string, mixed>  $payload
     * @return array{job_id: int, status: string}
     */
    public function acknowledgeJob(
        TallyAgent $agent,
        int $jobId,
        array $payload,
        ?string $clientIp = null,
    ): array {
        $incomingStatus = (string) ($payload['status'] ?? '');

        if (! in_array($incomingStatus, self::ALLOWED_ACK_STATUSES, true)) {
            throw new OutboxValidationException(
                'invalid_ack_status',
                'Unsupported outbox acknowledgement status.',
                422
            );
        }

        return DB::transaction(function () use ($agent, $jobId, $payload, $incomingStatus, $clientIp): array {
            $job = $this->outboxJobRepository
                ->getModel()
                ->newQuery()
                ->where('id', $jobId)
                ->lockForUpdate()
                ->first();

            if (! $job instanceof TallyOutboxJob) {
                throw new OutboxValidationException(
                    'outbox_job_not_found',
                    'Outbox job not found.',
                    404
                );
            }

            $company = $this->companyRepository->findForAgent((int) $job->tally_company_id, (int) $agent->id);

            if (! $company) {
                throw new OutboxValidationException(
                    'company_forbidden',
                    trans('tally_sync::app.api.company-forbidden'),
                    403
                );
            }

            $providedLeaseToken = (string) ($payload['lease_token'] ?? '');

            if (
                $job->status !== 'leased'
                || (int) $job->leased_by_agent_id !== (int) $agent->id
                || ! is_string($job->lease_token)
                || $job->lease_token === ''
                || ! hash_equals($job->lease_token, $providedLeaseToken)
            ) {
                throw new OutboxValidationException(
                    'invalid_lease_token',
                    'Outbox job lease token is invalid or no longer active.',
                    409
                );
            }

            $finalStatus = $incomingStatus;

            if (
                $finalStatus === 'failed'
                && (int) $job->attempts >= (int) $job->max_attempts
            ) {
                $finalStatus = 'dead_letter';
            }

            $tallyGuid = InputNormalizer::nullableString($payload['tally_guid'] ?? null, 64);

            $rawMasterId = $payload['tally_master_id'] ?? null;

            $tallyMasterId = (
                $rawMasterId !== null
                && $rawMasterId !== ''
                && ctype_digit((string) $rawMasterId)
            ) ? (int) $rawMasterId : null;

            $voucherNumber = InputNormalizer::nullableString($payload['tally_voucher_number'] ?? null, 80);

            $errorCode = InputNormalizer::nullableString($payload['error_code'] ?? null, 64);

            $errorMessage = InputNormalizer::nullableString($payload['error_message'] ?? null);

            $job->forceFill([
                'status' => $finalStatus,
                'lease_token' => null,
                'leased_by_agent_id' => null,
                'leased_until' => null,
                'tally_guid' => $tallyGuid ?? $job->tally_guid,
                'tally_master_id' => $tallyMasterId ?? $job->tally_master_id,
                'tally_voucher_number' => $voucherNumber ?? $job->tally_voucher_number,
                'error_code' => $errorCode,
                'error_message' => $errorMessage,
                'confirmed_at' => $finalStatus === 'confirmed' ? now() : $job->confirmed_at,
            ])->save();

            $requestXml = (string) ($payload['request_xml'] ?? '');

            $responseXml = isset($payload['response_xml']) && $payload['response_xml'] !== ''
                ? (string) $payload['response_xml']
                : null;

            $requestSha256 = InputNormalizer::nullableString($payload['request_sha256'] ?? null, 64)
                ?? hash('sha256', $requestXml);

            $readbackVerdict = InputNormalizer::nullableString($payload['readback_verdict'] ?? null, 24)
                ?? $this->deriveReadbackVerdict($job->posting_mode, $finalStatus);

            $this->auditLogRepository->create([
                'tally_company_id' => (int) $job->tally_company_id,
                'tally_outbox_job_id' => (int) $job->id,
                'tally_agent_id' => (int) $agent->id,
                'admin_id' => $job->approved_by_admin_id ?? $job->created_by_admin_id,
                'action_type' => $job->entity_type,
                'posting_mode' => $job->posting_mode,
                'remote_id' => $job->remote_id ?? $job->idempotency_key,
                'tally_guid' => $job->tally_guid,
                'request_sha256' => strtolower($requestSha256),
                'request_xml_encrypted' => Crypt::encryptString($requestXml),
                'response_xml_encrypted' => $responseXml !== null ? Crypt::encryptString($responseXml) : null,
                'counters_json' => is_array($payload['counters'] ?? null) ? $payload['counters'] : null,
                'readback_verdict' => $readbackVerdict,
                'error_code' => $errorCode,
                'error_message' => $errorMessage,
                'duration_ms' => InputNormalizer::nullableInt($payload['duration_ms'] ?? null),
                'client_ip' => InputNormalizer::nullableString($clientIp, 45),
                'created_at' => now(),
            ]);

            $dispatchedJobId = (int) $job->id;

            $dispatchedCompanyId = (int) $job->tally_company_id;

            $dispatchedGuid = $job->tally_guid;

            DB::afterCommit(static function () use ($dispatchedJobId, $dispatchedCompanyId, $finalStatus, $dispatchedGuid): void {
                TallyOutboxAcknowledged::dispatch(
                    $dispatchedJobId,
                    $dispatchedCompanyId,
                    $finalStatus,
                    $dispatchedGuid
                );
            });

            return [
                'job_id' => $dispatchedJobId,
                'status' => $finalStatus,
            ];
        });
    }

    /**
     * Execute all server-side anti-corruption pre-flight validations for an outbox write payload.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function runPreflightChecks(
        TallyCompany $company,
        string $entityType,
        array $payload,
        ?int $adminId,
    ): array {
        $requestedAction = strtolower(trim((string) ($payload['tally_action'] ?? $payload['action'] ?? '')));

        if (
            $requestedAction === 'delete'
            || str_contains(strtolower($entityType), 'delete')
        ) {
            throw new OutboxValidationException(
                'delete_action_forbidden',
                'ACTION="Delete" is permanently disabled; use safe ACTION="Cancel" reversal instead.',
                422
            );
        }

        if (! in_array($entityType, self::ALLOWED_ENTITY_TYPES, true)) {
            throw new OutboxValidationException(
                'unsupported_entity_type',
                "Unsupported outbox entity type: {$entityType}.",
                422
            );
        }

        $agent = $company->agent;

        if (
            $agent instanceof TallyAgent
            && $agent->is_educational_mode
            && ! $company->is_sandbox
        ) {
            throw new OutboxValidationException(
                'educational_mode_blocked',
                trans('tally_sync::app.safety.educational-blocked'),
                422
            );
        }

        $policy = $this->resolveWritePolicy($company);

        $postingMode = $this->resolvePostingMode($entityType, $payload, $policy);

        $tallyAction = $this->resolveTallyAction($entityType, $requestedAction, $payload);

        $voucherDate = InputNormalizer::nullableDate($payload['voucher_date'] ?? null);

        $isVoucherOrCancel = in_array($entityType, self::VOUCHER_ENTITY_TYPES, true)
            || $entityType === 'voucher_cancel';

        if ($isVoucherOrCancel) {
            $this->validateVoucherDateLocks($company, $voucherDate);

            if (
                $postingMode === 'regular'
                && $entityType !== 'voucher_cancel'
                && $voucherDate !== null
            ) {
                $this->guardAutoRenumberBackDate($company, $entityType, $payload, $voucherDate);
            }
        }

        if ($entityType === 'stock_journal') {
            $this->validateStockJournalLines($payload);
        }

        $entriesResult = $this->validateLedgerEntries($entityType, $payload, $policy);

        $gstMode = $this->validateIndianGst($company, $entityType, $payload, $entriesResult['normalized_entries']);

        $totalAmountPaise = $this->resolveTotalAmountPaise($payload, $entriesResult['total_debit_paise']);

        $requiresApproval = $this->determineRequiresApproval($company, $entityType, $payload, $policy, $totalAmountPaise, $adminId);

        return [
            'tally_action' => $tallyAction,
            'posting_mode' => $postingMode,
            'voucher_date' => $voucherDate,
            'gst_mode' => $gstMode,
            'requires_approval' => $requiresApproval,
            'normalized_entries' => $entriesResult['normalized_entries'],
            'total_debit_paise' => $entriesResult['total_debit_paise'],
            'total_credit_paise' => $entriesResult['total_credit_paise'],
            'net_sum_paise' => $entriesResult['net_sum_paise'],
            'total_amount_paise' => $totalAmountPaise,
        ];
    }

    /**
     * Merge company write policy overrides onto package defaults.
     *
     * @return array<string, mixed>
     */
    protected function resolveWritePolicy(TallyCompany $company): array
    {
        $defaults = (array) config('tally-sync.default_write_policy', []);

        $override = is_array($company->write_policy_json) ? $company->write_policy_json : [];

        $merged = array_merge($defaults, $override);

        $merged['voucher_modes'] = array_merge(
            (array) ($defaults['voucher_modes'] ?? []),
            (array) ($override['voucher_modes'] ?? [])
        );

        return $merged;
    }

    /**
     * Resolve safe posting mode, keeping quotations strictly optional and defaults optional.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $policy
     */
    protected function resolvePostingMode(string $entityType, array $payload, array $policy): string
    {
        if ($entityType === 'quotation') {
            return 'optional';
        }

        if ($entityType === 'voucher_cancel') {
            return 'cancel';
        }

        if (
            $entityType === 'ledger'
            || $entityType === 'stock_item'
        ) {
            return 'regular';
        }

        $requested = InputNormalizer::nullableString($payload['posting_mode'] ?? null);

        if (
            $requested !== null
            && in_array($requested, ['optional', 'regular'], true)
        ) {
            return $requested;
        }

        $voucherModes = (array) ($policy['voucher_modes'] ?? []);

        $configured = (string) ($voucherModes[$entityType] ?? $policy['default_posting_mode'] ?? 'optional');

        return in_array($configured, ['optional', 'regular'], true) ? $configured : 'optional';
    }

    /**
     * Validate that a voucher date sits inside the company financial year and min_writable_date lock.
     */
    protected function validateVoucherDateLocks(TallyCompany $company, ?string $voucherDate): void
    {
        if (
            $voucherDate === null
            || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $voucherDate)
        ) {
            throw new OutboxValidationException(
                'invalid_voucher_date',
                'A valid YYYY-MM-DD voucher date is required.',
                422
            );
        }

        $parsedDate = Carbon::createFromFormat('Y-m-d', $voucherDate);

        if (
            ! $parsedDate
            || $parsedDate->format('Y-m-d') !== $voucherDate
        ) {
            throw new OutboxValidationException(
                'invalid_voucher_date',
                'Voucher date is not a valid calendar date.',
                422
            );
        }

        $booksFrom = $company->books_from?->format('Y-m-d');

        if (
            $booksFrom !== null
            && $voucherDate < $booksFrom
        ) {
            throw new OutboxValidationException(
                'fy_date_out_of_range',
                "Voucher date {$voucherDate} precedes company books_from ({$booksFrom}).",
                422
            );
        }

        $endingAt = $company->ending_at?->format('Y-m-d');

        if (
            $endingAt !== null
            && $voucherDate > $endingAt
        ) {
            throw new OutboxValidationException(
                'fy_date_out_of_range',
                "Voucher date {$voucherDate} exceeds company financial year ending_at ({$endingAt}).",
                422
            );
        }

        $minWritableDate = $company->min_writable_date?->format('Y-m-d');

        if (
            $minWritableDate !== null
            && $voucherDate < $minWritableDate
        ) {
            throw new OutboxValidationException(
                'period_locked',
                trans('tally_sync::app.safety.period-locked', ['date' => $minWritableDate]),
                422
            );
        }
    }

    /**
     * Block back-dated Regular creates on Automatic + Auto Renumber voucher series.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function guardAutoRenumberBackDate(
        TallyCompany $company,
        string $entityType,
        array $payload,
        string $voucherDate,
    ): void {
        $lastVoucherDate = $company->last_voucher_date?->format('Y-m-d');

        if (
            $lastVoucherDate === null
            || $voucherDate >= $lastVoucherDate
        ) {
            return;
        }

        $voucherTypeName = strtolower(trim((string) ($payload['voucher_type'] ?? $entityType)));

        $seriesConfig = is_array($company->voucher_numbering_json) ? $company->voucher_numbering_json : [];

        foreach ($seriesConfig as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $entryName = strtolower(trim((string) ($entry['name'] ?? $entry['voucher_type'] ?? '')));

            $entryParent = strtolower(trim((string) ($entry['parent'] ?? $entry['voucher_type_parent'] ?? '')));

            if (
                $entryName !== $voucherTypeName
                && $entryParent !== strtolower($entityType)
            ) {
                continue;
            }

            if ($this->seriesUsesAutoRenumber($entry)) {
                throw new OutboxValidationException(
                    'auto_renumber_blocked',
                    trans('tally_sync::app.safety.auto-renumber-blocked'),
                    422
                );
            }
        }
    }

    /**
     * Inspect a synced voucher type numbering definition for Automatic Auto-Renumber behavior.
     *
     * @param  array<string, mixed>  $entry
     */
    protected function seriesUsesAutoRenumber(array $entry): bool
    {
        $method = strtolower(trim((string) ($entry['numbering_method'] ?? $entry['numbering'] ?? '')));

        $behavior = strtolower(trim((string) ($entry['numbering_behavior'] ?? $entry['behavior'] ?? '')));

        if (
            (bool) ($entry['auto_renumber'] ?? false)
            || (
                $method === 'automatic'
                && (
                    $behavior === ''
                    || str_contains($behavior, 'renumber')
                )
            )
        ) {
            return true;
        }

        $seriesList = is_array($entry['series'] ?? null) ? $entry['series'] : [];

        foreach ($seriesList as $series) {
            if (! is_array($series)) {
                continue;
            }

            $sMethod = strtolower(trim((string) ($series['numbering_method'] ?? $series['numbering'] ?? '')));

            $sBehavior = strtolower(trim((string) ($series['numbering_behavior'] ?? $series['behavior'] ?? '')));

            if (
                (bool) ($series['auto_renumber'] ?? false)
                || (
                    $sMethod === 'automatic'
                    && (
                        $sBehavior === ''
                        || str_contains($sBehavior, 'renumber')
                    )
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate integer-paise zero-sum balance, Dr/Cr polarity, and round-off limits on ledger entries.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $policy
     * @return array{normalized_entries: array<int, array<string, mixed>>, total_debit_paise: int, total_credit_paise: int, net_sum_paise: int}
     */
    protected function validateLedgerEntries(string $entityType, array $payload, array $policy): array
    {
        $rawEntries = is_array($payload['ledger_entries'] ?? null) ? $payload['ledger_entries'] : [];

        $nonAccountingTypes = ['voucher_cancel', 'ledger', 'stock_item', 'stock_journal', 'quotation'];

        if (
            $rawEntries === []
            && in_array($entityType, $nonAccountingTypes, true)
        ) {
            return [
                'normalized_entries' => [],
                'total_debit_paise' => 0,
                'total_credit_paise' => 0,
                'net_sum_paise' => 0,
            ];
        }

        if ($rawEntries === []) {
            throw new OutboxValidationException(
                'ledger_entries_required',
                'Accounting vouchers require balanced debit and credit ledger entries.',
                422
            );
        }

        $normalized = [];

        $totalDebitPaise = 0;

        $totalCreditPaise = 0;

        $netSumPaise = 0;

        $roundOffLimit = (int) ($policy['round_off_limit_paise'] ?? 100);

        $allowRoundOffOverride = (bool) ($payload['allow_round_off_override'] ?? false);

        foreach ($rawEntries as $index => $entry) {
            if (! is_array($entry)) {
                throw new OutboxValidationException(
                    'invalid_ledger_entry',
                    "Ledger entry at index {$index} must be an object.",
                    422
                );
            }

            $ledgerName = InputNormalizer::nullableString($entry['ledger_name'] ?? null, 255);

            if ($ledgerName === null) {
                throw new OutboxValidationException(
                    'missing_ledger_name',
                    "Ledger entry at index {$index} requires a synced ledger_name.",
                    422
                );
            }

            $paise = $this->extractSignedPaise($entry);

            if (array_key_exists('is_debit', $entry)) {
                $isDebit = (bool) $entry['is_debit'];

                if (
                    (
                        $isDebit
                        && $paise > 0
                    )
                    || (
                        ! $isDebit
                        && $paise < 0
                    )
                ) {
                    throw new OutboxValidationException(
                        'dr_cr_polarity_mismatch',
                        "Ledger entry '{$ledgerName}' has mismatched Dr/Cr polarity against signed amount.",
                        422
                    );
                }
            }

            $isRoundOff = (bool) ($entry['is_round_off'] ?? false)
                || str_contains(strtolower($ledgerName), 'round off');

            if (
                $isRoundOff
                && ! $allowRoundOffOverride
                && abs($paise) > $roundOffLimit
            ) {
                throw new OutboxValidationException(
                    'round_off_limit_exceeded',
                    "Round off exceeds configured limit of {$roundOffLimit} paise.",
                    422
                );
            }

            if ($paise < 0) {
                $totalDebitPaise += abs($paise);
            } else {
                $totalCreditPaise += $paise;
            }

            $netSumPaise += $paise;

            $normalized[] = array_merge($entry, [
                'ledger_guid' => InputNormalizer::nullableString($entry['ledger_guid'] ?? null, 64),
                'ledger_name' => $ledgerName,
                'is_party_ledger' => (bool) ($entry['is_party_ledger'] ?? false),
                'is_debit' => $paise < 0,
                'signed_amount_paise' => $paise,
                'signed_amount' => PaiseFormatter::toDecimal($paise),
            ]);
        }

        if ($netSumPaise !== 0) {
            throw new OutboxValidationException(
                'zero_sum_failed',
                trans('tally_sync::app.safety.zero-sum-failed'),
                422,
                [
                    'total_debit_paise' => $totalDebitPaise,
                    'total_credit_paise' => $totalCreditPaise,
                    'net_sum_paise' => $netSumPaise,
                ]
            );
        }

        return [
            'normalized_entries' => $normalized,
            'total_debit_paise' => $totalDebitPaise,
            'total_credit_paise' => $totalCreditPaise,
            'net_sum_paise' => $netSumPaise,
        ];
    }

    /**
     * Validate GSTIN checksum and Indian intra-state CGST+SGST vs inter-state IGST rules.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<int, array<string, mixed>>  $normalizedEntries
     */
    protected function validateIndianGst(
        TallyCompany $company,
        string $entityType,
        array $payload,
        array $normalizedEntries,
    ): string {
        $partyGstin = InputNormalizer::nullableString($payload['party_gstin'] ?? ($payload['gstin'] ?? null), 20);

        if (
            $partyGstin !== null
            && strtoupper($partyGstin) !== 'URP'
            && ! GstValidator::isValidGstin($partyGstin)
        ) {
            throw new OutboxValidationException(
                'invalid_gstin',
                'Party GSTIN failed 15-character Mod-36 checksum validation.',
                422
            );
        }

        if (
            $entityType === 'ledger'
            || $entityType === 'stock_item'
            || $entityType === 'voucher_cancel'
        ) {
            return 'not_applicable';
        }

        $cgstPaise = abs((int) ($payload['cgst_paise'] ?? 0));

        $sgstPaise = abs((int) ($payload['sgst_paise'] ?? 0));

        $igstPaise = abs((int) ($payload['igst_paise'] ?? 0));

        foreach ($normalizedEntries as $entry) {
            $taxType = strtolower(trim((string) ($entry['tax_type'] ?? '')));

            $name = strtolower((string) ($entry['ledger_name'] ?? ''));

            $absAmount = abs((int) $entry['signed_amount_paise']);

            if (
                $taxType === 'cgst'
                || (
                    $taxType === ''
                    && str_contains($name, 'cgst')
                )
            ) {
                $cgstPaise += $absAmount;
            } elseif (
                $taxType === 'sgst'
                || $taxType === 'utgst'
                || (
                    $taxType === ''
                    && (
                        str_contains($name, 'sgst')
                        || str_contains($name, 'utgst')
                    )
                )
            ) {
                $sgstPaise += $absAmount;
            } elseif (
                $taxType === 'igst'
                || (
                    $taxType === ''
                    && str_contains($name, 'igst')
                )
            ) {
                $igstPaise += $absAmount;
            }
        }

        $hasTax = ($cgstPaise + $sgstPaise + $igstPaise) > 0;

        if (
            $company->isNonGstBook()
            && ! $hasTax
        ) {
            return 'non_gst';
        }

        $placeOfSupply = InputNormalizer::nullableString($payload['place_of_supply'] ?? null, 80);

        $isInterState = GstValidator::isInterState(
            $company->gstin,
            $company->state_name,
            $partyGstin,
            $placeOfSupply
        );

        if (! $hasTax) {
            return $isInterState === true ? 'inter_state' : ($isInterState === false ? 'intra_state' : 'exempt');
        }

        if (
            $isInterState === true
            && (
                $cgstPaise > 0
                || $sgstPaise > 0
            )
        ) {
            throw new OutboxValidationException(
                'gst_inter_state_mismatch',
                'Inter-state supply must use IGST only and cannot include CGST or SGST.',
                422
            );
        }

        if (
            $isInterState === false
            && $igstPaise > 0
        ) {
            throw new OutboxValidationException(
                'gst_intra_state_mismatch',
                'Intra-state supply must use CGST and SGST and cannot include IGST.',
                422
            );
        }

        if (
            $isInterState === false
            && abs($cgstPaise - $sgstPaise) > 1
        ) {
            throw new OutboxValidationException(
                'gst_cgst_sgst_unbalanced',
                'Intra-state CGST and SGST amounts must match.',
                422
            );
        }

        if (
            $isInterState === null
            && $igstPaise > 0
            && $cgstPaise === 0
            && $sgstPaise === 0
        ) {
            return 'inter_state';
        }

        return $isInterState === true ? 'inter_state' : 'intra_state';
    }

    /**
     * Extract signed integer paise from an entry payload.
     *
     * @param  array<string, mixed>  $entry
     */
    protected function extractSignedPaise(array $entry): int
    {
        if (
            array_key_exists('signed_amount_paise', $entry)
            && $entry['signed_amount_paise'] !== null
            && $entry['signed_amount_paise'] !== ''
        ) {
            return (int) $entry['signed_amount_paise'];
        }

        if (
            array_key_exists('signed_amount', $entry)
            && $entry['signed_amount'] !== null
            && $entry['signed_amount'] !== ''
        ) {
            return PaiseFormatter::fromDecimal((string) $entry['signed_amount']);
        }

        throw new OutboxValidationException(
            'missing_ledger_amount',
            'Each ledger entry requires signed_amount_paise or signed_amount.',
            422
        );
    }

    /**
     * Resolve voucher total amount in integer paise for approval threshold comparison.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function resolveTotalAmountPaise(array $payload, int $totalDebitPaise): int
    {
        if (
            array_key_exists('total_amount_paise', $payload)
            && $payload['total_amount_paise'] !== null
            && $payload['total_amount_paise'] !== ''
        ) {
            return abs((int) $payload['total_amount_paise']);
        }

        if (
            array_key_exists('total_amount', $payload)
            && $payload['total_amount'] !== null
            && $payload['total_amount'] !== ''
        ) {
            return abs(PaiseFormatter::fromDecimal((string) $payload['total_amount']));
        }

        return $totalDebitPaise;
    }

    /**
     * Determine whether an outbox job must enter awaiting_approval under Maker-Checker policy.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $policy
     */
    protected function determineRequiresApproval(
        TallyCompany $company,
        string $entityType,
        array $payload,
        array $policy,
        int $totalAmountPaise,
        ?int $adminId,
    ): bool {
        if ((bool) ($payload['requires_approval'] ?? false)) {
            return true;
        }

        $thresholdPaise = (int) ($policy['require_two_step_approval_above_paise'] ?? 0);

        if (
            $thresholdPaise > 0
            && $totalAmountPaise > $thresholdPaise
        ) {
            return true;
        }

        if ($adminId === null) {
            return false;
        }

        if ($this->isSuperAdminOrCompanyOwner((int) $company->id, $adminId)) {
            return false;
        }

        $access = $this->findCompanyAccess((int) $company->id, $adminId);

        if (! $access instanceof TallyCompanyUserAccess) {
            return true;
        }

        $voucherPerms = is_array($access->voucher_permissions_json) ? $access->voucher_permissions_json : [];

        $typePerm = $voucherPerms[$entityType] ?? null;

        if (
            is_array($typePerm)
            && array_key_exists('requires_approval', $typePerm)
        ) {
            return (bool) $typePerm['requires_approval'];
        }

        return ! (bool) $access->can_approve_vouchers;
    }

    /**
     * Check whether an admin holds Super Admin privileges or Company Owner preset.
     */
    protected function isSuperAdminOrCompanyOwner(int $companyId, int $adminId): bool
    {
        $adminClass = AdminProxy::modelClass();

        $admin = $adminClass::query()->with('role')->find($adminId);

        if (
            $admin !== null
            && $admin->role?->permission_type === 'all'
        ) {
            return true;
        }

        $access = $this->findCompanyAccess($companyId, $adminId);

        return $access instanceof TallyCompanyUserAccess
            && $access->role_preset === 'owner';
    }

    /**
     * Check whether a staff admin holds explicit voucher approval permission on the company.
     */
    protected function hasApprovalPermission(int $companyId, int $adminId): bool
    {
        $access = $this->findCompanyAccess($companyId, $adminId);

        return $access instanceof TallyCompanyUserAccess
            && (bool) $access->can_approve_vouchers;
    }

    /**
     * Look up a company access assignment for an admin user.
     */
    protected function findCompanyAccess(int $companyId, int $adminId): ?TallyCompanyUserAccess
    {
        $record = $this->userAccessRepository
            ->getModel()
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->where('admin_id', $adminId)
            ->first();

        return $record instanceof TallyCompanyUserAccess ? $record : null;
    }

    /**
     * Look up the latest encrypted write audit log for a synced voucher to support full-body cancel.
     */
    protected function findOriginalAuditLog(int $companyId, TallyVoucher $voucher): ?TallyWriteAuditLog
    {
        $query = $this->auditLogRepository
            ->getModel()
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->where(function ($builder) use ($voucher): void {
                $builder->where('tally_guid', $voucher->tally_guid);

                if (InputNormalizer::nullableString($voucher->remote_id) !== null) {
                    $builder->orWhere('remote_id', $voucher->remote_id);
                }
            })
            ->orderByDesc('id');

        $log = $query->first();

        return $log instanceof TallyWriteAuditLog ? $log : null;
    }

    /**
     * Resolve safe Tally XML action allowing Create, Cancel, or Alter for web-managed masters.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function resolveTallyAction(string $entityType, string $requestedAction, array $payload): string
    {
        if ($entityType === 'voucher_cancel') {
            return 'Cancel';
        }

        if ($requestedAction === 'alter') {
            if (! in_array($entityType, ['ledger', 'stock_item'], true)) {
                throw new OutboxValidationException(
                    'alter_not_supported',
                    'ACTION="Alter" is only supported for ledger and stock_item masters.',
                    422
                );
            }

            $masterName = InputNormalizer::nullableString($payload['name'] ?? ($payload['master_name'] ?? null), 255);

            if ($masterName === null) {
                throw new OutboxValidationException(
                    'master_name_required',
                    'Altering a ledger or stock item requires a non-empty master name.',
                    422
                );
            }

            return 'Alter';
        }

        return 'Create';
    }

    /**
     * Validate that a Stock Journal includes at least one outflow and one inflow inventory line.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function validateStockJournalLines(array $payload): void
    {
        $lines = is_array($payload['lines'] ?? null) ? $payload['lines'] : [];

        $hasOut = false;

        $hasIn = false;

        foreach ($lines as $index => $line) {
            if (! is_array($line)) {
                throw new OutboxValidationException(
                    'invalid_stock_journal_line',
                    "Stock Journal line at index {$index} must be an object.",
                    422
                );
            }

            $itemName = InputNormalizer::nullableString($line['stock_item_name'] ?? ($line['name'] ?? null), 255);

            if ($itemName === null) {
                throw new OutboxValidationException(
                    'missing_stock_item_name',
                    "Stock Journal line at index {$index} requires a stock_item_name.",
                    422
                );
            }

            $qty = (float) ($line['qty'] ?? $line['billed_qty'] ?? 0);

            if ($qty <= 0) {
                throw new OutboxValidationException(
                    'invalid_stock_journal_qty',
                    "Stock Journal line '{$itemName}' requires a positive quantity.",
                    422
                );
            }

            $direction = strtolower(trim((string) ($line['direction'] ?? '')));

            if ($direction === 'out') {
                $hasOut = true;
            } elseif ($direction === 'in') {
                $hasIn = true;
            } else {
                throw new OutboxValidationException(
                    'invalid_stock_journal_direction',
                    "Stock Journal line '{$itemName}' direction must be 'in' or 'out'.",
                    422
                );
            }
        }

        if (
            ! $hasOut
            || ! $hasIn
        ) {
            throw new OutboxValidationException(
                'stock_journal_lines_required',
                'Stock Journal requires at least one outflow (out) and one inflow (in) inventory line.',
                422
            );
        }
    }

    /**
     * Derive a default read-back verdict string when not explicitly supplied by the agent.
     */
    protected function deriveReadbackVerdict(string $postingMode, string $finalStatus): string
    {
        if (
            $postingMode === 'cancel'
            && $finalStatus === 'confirmed'
        ) {
            return 'cancelled_verified';
        }

        return match ($finalStatus) {
            'confirmed' => 'confirmed',
            'mismatch' => 'mismatch',
            'posted_unverified' => 'not_found',
            default => 'failed',
        };
    }
}
