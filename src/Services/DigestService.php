<?php

namespace OpenTally\BagistoTallySync\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenTally\BagistoTallySync\Contracts\TallyNotifierContract;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Repositories\TallyCommunicationLogRepository;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;
use OpenTally\BagistoTallySync\Support\TallyLocale;

class DigestService
{
    /**
     * Create a new service instance.
     */
    public function __construct(
        protected AnalyticsService $analyticsService,
        protected AgeingService $ageingService,
        protected ReportSnapshotService $reportSnapshotService,
        protected PdfRendererService $pdfRendererService,
        protected TallyCommunicationLogRepository $communicationLogRepository,
        protected TallyNotifierContract $notifier,
    ) {}

    /**
     * Build a structured daily evening owner digest summary for a company and date.
     *
     * @return array<string, mixed>
     */
    public function buildDailyDigest(TallyCompany $company, ?string $date = null, string $locale = 'hi_Latn'): array
    {
        $targetDate = $date ?? Carbon::now('Asia/Kolkata')->format('Y-m-d');

        $resolvedLocale = TallyLocale::normalize($locale);

        $kpis = $this->analyticsService->dashboardKpis((int) $company->id, $targetDate, $targetDate);

        $ageing = $this->ageingService->computeAgeing((int) $company->id, 'receivable', $targetDate);

        return [
            'company_id' => (int) $company->id,
            'company_name' => $company->name,
            'date' => $targetDate,
            'locale' => $resolvedLocale,
            'kpis' => $kpis,
            'receivables_total_paise' => $ageing['totals']['closing_balance_paise'],
            'overdue_parties_count' => count($ageing['parties']),
            'summary_text' => sprintf(
                '%s (%s) — Sales: %s | Receipts: %s | Purchase: %s | Cash & Bank: %s',
                $company->name,
                $targetDate,
                $kpis['sales']['formatted'],
                $kpis['receipts']['formatted'],
                $kpis['purchase']['formatted'],
                $kpis['cash_bank']['formatted'],
            ),
        ];
    }

    /**
     * Deliver a deduplicated daily evening owner digest through TallyNotifierContract.
     *
     * @return array<string, mixed>
     */
    public function sendDailyDigest(TallyCompany $company, ?string $date = null, string $locale = 'hi_Latn'): array
    {
        $targetDate = $date ?? Carbon::now('Asia/Kolkata')->format('Y-m-d');

        $resolvedLocale = TallyLocale::normalize($locale);

        $dedupeKey = hash('sha256', "daily_digest|{$company->id}|{$targetDate}");

        $now = now();

        $affected = DB::table('tally_communication_logs')->insertOrIgnore([
            'tally_company_id' => (int) $company->id,
            'dedupe_key' => $dedupeKey,
            'channel' => 'whatsapp_cloud',
            'message_type' => 'daily_digest',
            'locale' => $resolvedLocale,
            'status' => 'queued',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($affected !== 1) {
            return [
                'status' => 'duplicate_skipped',
                'date' => $targetDate,
            ];
        }

        $digest = $this->buildDailyDigest($company, $targetDate, $resolvedLocale);

        $delivery = $this->notifier->sendDigest($digest);

        $finalStatus = (string) ($delivery['status'] ?? 'sent');

        if ($finalStatus === 'skipped') {
            $finalStatus = 'sent';
        }

        $logId = (int) DB::table('tally_communication_logs')
            ->where('tally_company_id', (int) $company->id)
            ->where('dedupe_key', $dedupeKey)
            ->value('id');

        $this->communicationLogRepository->update([
            'status' => $finalStatus,
            'provider_ref' => isset($delivery['provider_ref']) ? (string) $delivery['provider_ref'] : null,
            'sent_at' => $finalStatus === 'sent' ? now() : null,
        ], $logId);

        return array_merge($digest, [
            'status' => $finalStatus,
            'log_id' => $logId,
        ]);
    }

    /**
     * Compile and persist a Monthly Business Report PDF on private storage and log delivery.
     *
     * @return array<string, mixed>
     */
    public function generateMonthlyBusinessReport(
        TallyCompany $company,
        ?int $year = null,
        ?int $month = null,
        string $locale = 'en',
    ): array {
        $prevMonth = Carbon::now('Asia/Kolkata')->subMonthNoOverflow();

        $resolvedYear = $year ?? $prevMonth->year;

        $resolvedMonth = $month ?? $prevMonth->month;

        $periodStart = Carbon::create($resolvedYear, $resolvedMonth, 1, 0, 0, 0, 'Asia/Kolkata');

        $from = $periodStart->format('Y-m-d');

        $to = $periodStart->copy()->endOfMonth()->format('Y-m-d');

        $monthKey = $periodStart->format('Y-m');

        $resolvedLocale = TallyLocale::normalize($locale);

        $reportData = [
            'month_label' => $periodStart->format('F Y'),
            'period_from' => $from,
            'period_to' => $to,
            'kpis' => $this->analyticsService->dashboardKpis((int) $company->id, $from, $to),
            'top_customers' => $this->analyticsService->topCustomers((int) $company->id, $from, $to, 5),
            'top_items' => $this->analyticsService->topItems((int) $company->id, $from, $to, 5),
            'ageing' => $this->ageingService->computeAgeing((int) $company->id, 'receivable', $to),
            'gst' => $this->analyticsService->gstSummary((int) $company->id, $from, $to),
            'pnl_snapshot' => $this->reportSnapshotService->getLatestSnapshot((int) $company->id, 'profit_and_loss'),
        ];

        $pdfBytes = $this->pdfRendererService->renderMonthlyReportPdf($company, $reportData, $resolvedLocale);

        $disk = (string) config('tally-sync.backup_disk', 'private');

        $storagePath = "tally-reports/company-{$company->id}/monthly-{$monthKey}.pdf";

        Storage::disk($disk)->put($storagePath, $pdfBytes);

        $dedupeKey = hash('sha256', "monthly_digest|{$company->id}|{$monthKey}");

        $now = now();

        DB::table('tally_communication_logs')->insertOrIgnore([
            'tally_company_id' => (int) $company->id,
            'dedupe_key' => $dedupeKey,
            'channel' => 'email',
            'message_type' => 'monthly_digest',
            'locale' => $resolvedLocale,
            'status' => 'sent',
            'provider_ref' => $storagePath,
            'sent_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'company_id' => (int) $company->id,
            'month' => $monthKey,
            'storage_disk' => $disk,
            'storage_path' => $storagePath,
            'bytes' => strlen($pdfBytes),
            'sales_formatted' => PaiseFormatter::formatInr((int) $reportData['kpis']['sales']['amount_paise']),
        ];
    }
}
