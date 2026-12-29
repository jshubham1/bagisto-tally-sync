<?php

namespace OpenTally\BagistoTallySync\Services;

use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Exceptions\IngestException;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyReportSnapshot;
use OpenTally\BagistoTallySync\Models\TallySyncRun;
use OpenTally\BagistoTallySync\Repositories\TallyCompanyRepository;
use OpenTally\BagistoTallySync\Repositories\TallyReportSnapshotRepository;
use OpenTally\BagistoTallySync\Support\InputNormalizer;

class ReportSnapshotService
{
    /**
     * Create a new service instance.
     */
    public function __construct(
        protected IngestCoordinatorService $coordinator,
        protected TallyCompanyRepository $companyRepository,
        protected TallyReportSnapshotRepository $snapshotRepository,
    ) {}

    /**
     * Synchronously ingest paired-extent verified authoritative Tally report snapshots.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function ingest(
        TallyAgent $agent,
        int $companyId,
        string $idempotencyKey,
        string $payloadHash,
        array $payload,
    ): array {
        return $this->coordinator->execute(
            $agent,
            $companyId,
            'reports',
            $idempotencyKey,
            $payloadHash,
            [
                'sync_batch_id' => $payload['sync_batch_id'] ?? null,
                'chunk_index' => $payload['chunk_index'] ?? 0,
                'total_chunks' => $payload['total_chunks'] ?? 1,
            ],
            function (TallyCompany $company, TallySyncRun $syncRun, bool $batchWillComplete) use ($payload): array {
                return $this->applyReportsPayload($company, $payload);
            }
        );
    }

    /**
     * Fetch and decode the latest authoritative Tally report snapshot for a company and report type.
     *
     * @return array<string, mixed>|null
     */
    public function getLatestSnapshot(
        int $companyId,
        string $reportType,
        ?string $periodFrom = null,
        ?string $periodTo = null,
    ): ?array {
        $allowedTypes = (array) config('tally-sync.allowed_report_types', []);

        if (! in_array($reportType, $allowedTypes, true)) {
            return null;
        }

        $query = $this->snapshotRepository
            ->getModel()
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->where('report_type', $reportType);

        if ($periodFrom !== null) {
            $query->where('period_from', $periodFrom);
        }

        if ($periodTo !== null) {
            $query->where('period_to', $periodTo);
        }

        $snapshot = $query
            ->orderByDesc('fetched_at')
            ->orderByDesc('id')
            ->first();

        if (! $snapshot instanceof TallyReportSnapshot) {
            return null;
        }

        return $this->formatSnapshot($snapshot);
    }

    /**
     * Return a summary of the latest stored snapshot across every allowlisted Tally report type.
     *
     * @return array<string, array<string, mixed>|null>
     */
    public function listAvailableSnapshots(int $companyId): array
    {
        $allowedTypes = (array) config('tally-sync.allowed_report_types', []);

        $snapshots = $this->snapshotRepository
            ->getModel()
            ->newQuery()
            ->where('tally_company_id', $companyId)
            ->orderByDesc('fetched_at')
            ->orderByDesc('id')
            ->get();

        $latestByType = [];

        foreach ($allowedTypes as $type) {
            $latestByType[(string) $type] = null;
        }

        foreach ($snapshots as $snapshot) {
            $type = (string) $snapshot->report_type;

            if (
                array_key_exists($type, $latestByType)
                && $latestByType[$type] === null
            ) {
                $latestByType[$type] = $this->formatSnapshot($snapshot, false);
            }
        }

        return $latestByType;
    }

    /**
     * Signal the linked Windows connector on its next heartbeat to refresh authoritative reports.
     */
    public function requestRefresh(TallyCompany $company): TallyCompany
    {
        return $this->companyRepository->update([
            'report_refresh_requested_at' => now(),
        ], $company->id);
    }

    /**
     * Validate allowlisted report types and upsert snapshots inside the active transaction.
     *
     * @param  array<string, mixed>  $payload
     * @return array{rows_received: int, rows_upserted: int, rows_deleted: int}
     */
    protected function applyReportsPayload(TallyCompany $company, array $payload): array
    {
        $reports = is_array($payload['reports'] ?? null) ? $payload['reports'] : [];

        if ($reports === []) {
            return [
                'rows_received' => 0,
                'rows_upserted' => 0,
                'rows_deleted' => 0,
            ];
        }

        $allowedTypes = (array) config('tally-sync.allowed_report_types', []);

        $now = now();

        $rows = [];

        foreach ($reports as $report) {
            $reportType = (string) ($report['report_type'] ?? '');

            if (! in_array($reportType, $allowedTypes, true)) {
                throw new IngestException(
                    'invalid_report_type',
                    trans('tally_sync::app.api.invalid-report-type'),
                    422
                );
            }

            $periodFrom = InputNormalizer::nullableDate($report['period_from'] ?? null);

            $periodTo = InputNormalizer::nullableDate($report['period_to'] ?? null);

            $encodedPayload = is_string($report['payload_json'] ?? null)
                ? $report['payload_json']
                : json_encode($report['payload'] ?? [], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            $checksum = InputNormalizer::nullableString($report['checksum_sha256'] ?? null, 64)
                ?? hash('sha256', (string) $encodedPayload);

            $reportKeyHash = hash('sha256', "{$reportType}|{$periodFrom}|{$periodTo}");

            $rows[] = [
                'tally_company_id' => $company->id,
                'report_key_hash' => $reportKeyHash,
                'report_type' => $reportType,
                'period_from' => $periodFrom,
                'period_to' => $periodTo,
                'alt_mst_id' => (int) ($report['alt_mst_id'] ?? 0),
                'alt_vch_id' => (int) ($report['alt_vch_id'] ?? 0),
                'payload_json' => $encodedPayload,
                'is_balanced' => array_key_exists('is_balanced', $report)
                    && $report['is_balanced'] !== null
                    ? (bool) $report['is_balanced']
                    : null,
                'checksum_sha256' => $checksum,
                'fetched_at' => InputNormalizer::nullableString($report['fetched_at'] ?? null) ?? $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('tally_report_snapshots')->upsert(
            $rows,
            ['tally_company_id', 'report_key_hash'],
            [
                'report_type',
                'period_from',
                'period_to',
                'alt_mst_id',
                'alt_vch_id',
                'payload_json',
                'is_balanced',
                'checksum_sha256',
                'fetched_at',
                'updated_at',
            ]
        );

        $this->companyRepository->update([
            'report_refresh_requested_at' => null,
        ], $company->id);

        return [
            'rows_received' => count($reports),
            'rows_upserted' => count($rows),
            'rows_deleted' => 0,
        ];
    }

    /**
     * Format a report snapshot model into a clean array with decoded payload and checksum status.
     *
     * @return array<string, mixed>
     */
    protected function formatSnapshot(TallyReportSnapshot $snapshot, bool $includePayload = true): array
    {
        $rawJson = (string) $snapshot->payload_json;

        $decoded = $includePayload ? json_decode($rawJson, true) : null;

        return [
            'id' => (int) $snapshot->id,
            'tally_company_id' => (int) $snapshot->tally_company_id,
            'report_type' => $snapshot->report_type,
            'period_from' => $snapshot->period_from?->format('Y-m-d'),
            'period_to' => $snapshot->period_to?->format('Y-m-d'),
            'alt_mst_id' => (int) $snapshot->alt_mst_id,
            'alt_vch_id' => (int) $snapshot->alt_vch_id,
            'is_balanced' => $snapshot->is_balanced,
            'checksum_sha256' => $snapshot->checksum_sha256,
            'checksum_valid' => hash_equals((string) $snapshot->checksum_sha256, hash('sha256', $rawJson)),
            'fetched_at' => $snapshot->fetched_at?->toIso8601String(),
            'payload' => is_array($decoded) ? $decoded : null,
        ];
    }
}
