<?php

namespace OpenTally\BagistoTallySync\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use OpenTally\BagistoTallySync\Contracts\TallyNotifierContract;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Repositories\TallyCommunicationLogRepository;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;
use OpenTally\BagistoTallySync\Support\TallyLocale;
use Throwable;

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
                '%s (%s) — Sales: %s | Receipts: %s | Purchase: %s | Payments: %s | Expenses: %s | Cash & Bank: %s | Overdue Parties: %d',
                $company->name,
                $targetDate,
                $kpis['sales']['formatted'],
                $kpis['receipts']['formatted'],
                $kpis['purchase']['formatted'],
                $kpis['payments']['formatted'],
                $kpis['expenses']['formatted'],
                $kpis['cash_bank']['formatted'],
                count($ageing['parties']),
            ),
        ];
    }

    /**
     * Deliver a deduplicated daily evening owner digest via WhatsApp Cloud or real Laravel Mail.
     *
     * @return array<string, mixed>
     */
    public function sendDailyOwnerDigest(
        TallyCompany $company,
        ?string $date = null,
        string $locale = 'hi_Latn',
        ?string $recipientEmail = null,
    ): array {
        return $this->sendDailyDigest($company, $date, $locale, $recipientEmail);
    }

    /**
     * Deliver a deduplicated daily evening owner digest via notifier or real email fallback.
     *
     * @return array<string, mixed>
     */
    public function sendDailyDigest(
        TallyCompany $company,
        ?string $date = null,
        string $locale = 'hi_Latn',
        ?string $recipientEmail = null,
    ): array {
        $targetDate = $date ?? Carbon::now('Asia/Kolkata')->format('Y-m-d');

        $resolvedLocale = TallyLocale::normalize($locale);

        $dedupeKey = hash('sha256', "daily_digest|{$company->id}|{$targetDate}");

        $now = now();

        $affected = DB::table('tally_communication_logs')->insertOrIgnore([
            'tally_company_id' => (int) $company->id,
            'dedupe_key' => $dedupeKey,
            'channel' => 'email',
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

        $waCloudDelivered = (bool) ($delivery['sent'] ?? false)
            && (string) ($delivery['channel'] ?? '') === 'whatsapp_cloud';

        $targetEmail = $this->resolveOwnerEmail($company, $recipientEmail, 'digest_email');

        $emailSent = false;

        $emailError = null;

        $recipientMasked = $targetEmail !== null ? $this->maskEmail($targetEmail) : null;

        if ($targetEmail !== null) {
            try {
                Mail::to($targetEmail)->send(new TallyNotificationMail(
                    "{$company->name} — Daily Business Summary ({$targetDate})",
                    $digest['summary_text']
                ));

                $emailSent = true;
            } catch (Throwable) {
                $emailSent = false;
                $emailError = 'mail_delivery_failed';
            }
        } else {
            $emailError = 'missing_owner_email';
        }

        if (
            $recipientEmail !== null
            && ! $emailSent
        ) {
            $channel = 'email';
            $finalStatus = 'failed';
            $providerRef = null;
            $errorCode = $emailError;
        } elseif ($emailSent) {
            $channel = $waCloudDelivered ? 'whatsapp_cloud' : 'email';
            $finalStatus = 'sent';
            $providerRef = $waCloudDelivered && isset($delivery['provider_ref'])
                ? (string) $delivery['provider_ref']
                : null;
            $errorCode = null;
        } elseif ($waCloudDelivered) {
            $channel = 'whatsapp_cloud';
            $finalStatus = 'sent';
            $providerRef = isset($delivery['provider_ref']) ? (string) $delivery['provider_ref'] : null;
            $errorCode = null;
        } else {
            $channel = 'email';
            $finalStatus = 'failed';
            $providerRef = null;
            $errorCode = $emailError ?? 'delivery_failed';
        }

        $logId = (int) DB::table('tally_communication_logs')
            ->where('tally_company_id', (int) $company->id)
            ->where('dedupe_key', $dedupeKey)
            ->value('id');

        $this->communicationLogRepository->update([
            'channel' => $channel,
            'status' => $finalStatus,
            'provider_ref' => $providerRef,
            'error_code' => $errorCode,
            'recipient_masked' => $recipientMasked,
            'sent_at' => $finalStatus === 'sent' ? now() : null,
        ], $logId);

        return array_merge($digest, [
            'channel' => $channel,
            'status' => $finalStatus,
            'email_sent' => $emailSent,
            'error_code' => $errorCode,
            'log_id' => $logId,
        ]);
    }

    /**
     * Compile a Monthly Business Report PDF, archive it on private storage, and email it honestly.
     *
     * @return array<string, mixed>
     */
    public function generateMonthlyBusinessReport(
        TallyCompany $company,
        ?int $year = null,
        ?int $month = null,
        string $locale = 'en',
        ?string $recipientEmail = null,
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

        $targetEmail = $this->resolveOwnerEmail($company, $recipientEmail, 'monthly_report_email');

        $status = 'failed';

        $errorCode = 'missing_owner_email';

        $recipientMasked = $targetEmail !== null ? $this->maskEmail($targetEmail) : null;

        if ($targetEmail !== null) {
            $summaryBody = implode("\n", [
                "{$company->name} — Monthly Business Report ({$reportData['month_label']})",
                "Period: {$from} to {$to}",
                '',
                'Sales: '.($reportData['kpis']['sales']['formatted'] ?? '₹0.00'),
                'Purchases: '.($reportData['kpis']['purchase']['formatted'] ?? '₹0.00'),
                'Receipts: '.($reportData['kpis']['receipts']['formatted'] ?? '₹0.00'),
                'Payments: '.($reportData['kpis']['payments']['formatted'] ?? '₹0.00'),
                'Expenses: '.($reportData['kpis']['expenses']['formatted'] ?? '₹0.00'),
                'Receivables: '.($reportData['kpis']['receivables']['formatted'] ?? '₹0.00'),
                'Net GST Payable (Books GSTR-3B): '.PaiseFormatter::formatInr((int) ($reportData['gst']['gstr3b']['net_total_payable_paise'] ?? 0)),
                '',
                'The complete Monthly Business Report PDF is attached.',
            ]);

            try {
                Mail::to($targetEmail)->send(new TallyNotificationMail(
                    "{$company->name} — Monthly Business Report ({$reportData['month_label']})",
                    $summaryBody,
                    $pdfBytes,
                    "monthly-business-report-{$monthKey}.pdf",
                    'application/pdf'
                ));

                $status = 'sent';
                $errorCode = null;
            } catch (Throwable) {
                $status = 'failed';
                $errorCode = 'mail_delivery_failed';
            }
        }

        $dedupeKey = hash('sha256', "monthly_digest|{$company->id}|{$monthKey}");

        $now = now();

        DB::table('tally_communication_logs')->insertOrIgnore([
            'tally_company_id' => (int) $company->id,
            'dedupe_key' => $dedupeKey,
            'channel' => 'email',
            'message_type' => 'monthly_digest',
            'recipient_masked' => $recipientMasked,
            'locale' => $resolvedLocale,
            'status' => $status,
            'provider_ref' => $storagePath,
            'error_code' => $errorCode,
            'sent_at' => $status === 'sent' ? $now : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'company_id' => (int) $company->id,
            'month' => $monthKey,
            'storage_disk' => $disk,
            'storage_path' => $storagePath,
            'bytes' => strlen($pdfBytes),
            'status' => $status,
            'email_sent' => $status === 'sent',
            'error_code' => $errorCode,
            'sales_formatted' => PaiseFormatter::formatInr((int) $reportData['kpis']['sales']['amount_paise']),
        ];
    }

    /**
     * Resolve the owner notification email from explicit input, company settings, or admin records.
     */
    protected function resolveOwnerEmail(TallyCompany $company, ?string $explicitEmail, string $settingKey): ?string
    {
        $settings = is_array($company->settings_json) ? $company->settings_json : [];

        $candidates = [
            $explicitEmail,
            $settings[$settingKey] ?? null,
            $settings['digest_email'] ?? null,
            $settings['owner_email'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (
                is_string($candidate)
                && trim($candidate) !== ''
                && filter_var(trim($candidate), FILTER_VALIDATE_EMAIL) !== false
            ) {
                return trim($candidate);
            }
        }

        $ownerEmail = DB::table('tally_company_user_access as tcua')
            ->join('admins as a', 'a.id', '=', 'tcua.admin_id')
            ->where('tcua.tally_company_id', $company->id)
            ->where('tcua.role_preset', 'owner')
            ->where('a.status', 1)
            ->orderBy('tcua.id')
            ->value('a.email');

        if (
            is_string($ownerEmail)
            && filter_var(trim($ownerEmail), FILTER_VALIDATE_EMAIL) !== false
        ) {
            return trim($ownerEmail);
        }

        $superAdminEmail = DB::table('admins as a')
            ->join('roles as r', 'r.id', '=', 'a.role_id')
            ->where('r.permission_type', 'all')
            ->where('a.status', 1)
            ->orderBy('a.id')
            ->value('a.email');

        if (
            is_string($superAdminEmail)
            && filter_var(trim($superAdminEmail), FILTER_VALIDATE_EMAIL) !== false
        ) {
            return trim($superAdminEmail);
        }

        return null;
    }

    /**
     * Mask an email address before persisting it into communication audit logs.
     */
    protected function maskEmail(string $email): string
    {
        $clean = trim($email);

        if (! str_contains($clean, '@')) {
            return '****';
        }

        [$local, $domain] = explode('@', $clean, 2);

        $maskedLocal = strlen($local) <= 2
            ? str_repeat('*', strlen($local))
            : substr($local, 0, 2).str_repeat('*', max(2, strlen($local) - 2));

        return "{$maskedLocal}@{$domain}";
    }
}
