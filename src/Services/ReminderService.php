<?php

namespace OpenTally\BagistoTallySync\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use OpenTally\BagistoTallySync\Contracts\TallyNotifierContract;
use OpenTally\BagistoTallySync\Jobs\SendScheduledRemindersJob;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyLedger;
use OpenTally\BagistoTallySync\Models\TallyReminderRule;
use OpenTally\BagistoTallySync\Repositories\TallyCommunicationLogRepository;
use OpenTally\BagistoTallySync\Repositories\TallyLedgerRepository;
use OpenTally\BagistoTallySync\Repositories\TallyReminderRuleRepository;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;
use OpenTally\BagistoTallySync\Support\TallyLocale;
use OpenTally\BagistoTallySync\Support\UpiQrBuilder;
use Throwable;

class ReminderService
{
    /**
     * Create a new service instance.
     */
    public function __construct(
        protected TallyReminderRuleRepository $reminderRuleRepository,
        protected TallyCommunicationLogRepository $communicationLogRepository,
        protected TallyLedgerRepository $ledgerRepository,
        protected TallyNotifierContract $notifier,
    ) {}

    /**
     * Evaluate all enabled reminder rules, skip bills settled by receipts, and claim deterministic dedupe keys.
     *
     * @return array{rules_evaluated: int, reminders_queued: int, skipped_paid: int, skipped_duplicate: int}
     */
    public function evaluateAndDispatchDueRules(?Carbon $nowIst = null): array
    {
        $ist = ($nowIst ?? Carbon::now('Asia/Kolkata'))->copy()->setTimezone('Asia/Kolkata');

        $scheduledDate = $ist->format('Y-m-d');

        $currentTimeIst = $ist->format('H:i');

        $rules = $this->reminderRuleRepository
            ->getModel()
            ->newQuery()
            ->with('company')
            ->where('is_enabled', true)
            ->orderBy('id')
            ->get();

        $rulesEvaluated = 0;

        $remindersQueued = 0;

        $skippedPaid = 0;

        $skippedDuplicate = 0;

        foreach ($rules as $rule) {
            $company = $rule->company;

            if (! $company instanceof TallyCompany) {
                continue;
            }

            if ($currentTimeIst < (string) $rule->send_time_ist) {
                continue;
            }

            $rulesEvaluated++;

            $bills = $this->fetchMatchingReceivableBills($rule);

            $minOverduePaise = PaiseFormatter::fromDecimal((string) $rule->min_overdue_amount);

            $ledgers = $this->ledgerRepository
                ->getModel()
                ->newQuery()
                ->where('tally_company_id', $company->id)
                ->whereIn('tally_guid', $bills->pluck('ledger_guid')->unique()->values()->all())
                ->get()
                ->keyBy('tally_guid');

            foreach ($bills as $bill) {
                $pendingPaise = PaiseFormatter::fromDecimal((string) $bill->pending_amount);

                $dueAmountPaise = $pendingPaise < 0 ? abs($pendingPaise) : 0;

                if (
                    $dueAmountPaise <= 0
                    || $dueAmountPaise < $minOverduePaise
                ) {
                    continue;
                }

                if (! $this->isBillDueForRule($rule, $bill, $ist)) {
                    continue;
                }

                $ledger = $ledgers->get($bill->ledger_guid);

                if (
                    $rule->auto_stop_on_paid
                    && $this->isBillSettledBySyncedReceipt($company->id, $bill, $ledger, $dueAmountPaise)
                ) {
                    $skippedPaid++;

                    continue;
                }

                $dedupeKey = $this->computeDedupeKey(
                    (int) $rule->id,
                    (string) $bill->ledger_guid,
                    (string) $bill->bill_key_hash,
                    $scheduledDate
                );

                $recipient = $this->resolveRecipient($rule->channel, $ledger);

                $locale = TallyLocale::normalize((string) $rule->template_locale);

                $now = now();

                $affectedRows = DB::table('tally_communication_logs')->insertOrIgnore([
                    'tally_company_id' => (int) $company->id,
                    'dedupe_key' => $dedupeKey,
                    'channel' => (string) $rule->channel,
                    'message_type' => 'payment_reminder',
                    'ledger_guid' => (string) $bill->ledger_guid,
                    'reference_type' => 'tally_reminder_rule',
                    'reference_id' => (int) $rule->id,
                    'recipient_masked' => $this->maskRecipient($recipient),
                    'locale' => $locale,
                    'status' => 'queued',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                if ($affectedRows !== 1) {
                    $skippedDuplicate++;

                    continue;
                }

                $logId = (int) DB::table('tally_communication_logs')
                    ->where('tally_company_id', (int) $company->id)
                    ->where('dedupe_key', $dedupeKey)
                    ->value('id');

                $upiVpa = is_array($company->settings_json)
                    ? ($company->settings_json['upi_vpa'] ?? null)
                    : null;

                $publicPdfUrl = $ledger instanceof TallyLedger
                    ? $this->buildSignedStatementPdfUrl($company, $ledger, $locale)
                    : null;

                $built = $this->buildReminderMessage(
                    $company,
                    [
                        'party_name' => (string) $bill->party_name,
                        'amount_paise' => $dueAmountPaise,
                        'bill_name' => (string) $bill->bill_name,
                        'due_date' => (string) ($bill->due_date ?? $bill->bill_date ?? $scheduledDate),
                        'mobile' => $ledger?->mobile ?? $ledger?->phone,
                    ],
                    $locale,
                    is_string($upiVpa) ? $upiVpa : null,
                    $publicPdfUrl,
                );

                SendScheduledRemindersJob::dispatch($logId, [
                    'company_id' => (int) $company->id,
                    'rule_id' => (int) $rule->id,
                    'channel' => (string) $rule->channel,
                    'locale' => $locale,
                    'recipient' => $recipient,
                    'party_name' => (string) $bill->party_name,
                    'bill_name' => (string) $bill->bill_name,
                    'amount_paise' => $dueAmountPaise,
                    'message' => $built['message'],
                    'upi_uri' => $built['upi_uri'],
                    'statement_url' => $publicPdfUrl,
                    'wa_me_url' => $built['wa_me_url'],
                ]);

                $remindersQueued++;
            }

            $this->reminderRuleRepository->update([
                'last_run_at' => now(),
            ], $rule->id);
        }

        return [
            'rules_evaluated' => $rulesEvaluated,
            'reminders_queued' => $remindersQueued,
            'skipped_paid' => $skippedPaid,
            'skipped_duplicate' => $skippedDuplicate,
        ];
    }

    /**
     * Build a localized payment reminder message with optional NPCI UPI URI and wa.me link.
     *
     * @param  array<string, mixed>  $billContext
     * @return array{message: string, upi_uri: string|null, wa_me_url: string|null, locale: string}
     */
    public function buildReminderMessage(
        TallyCompany $company,
        array $billContext,
        string $locale = 'hi_Latn',
        ?string $upiVpa = null,
        ?string $statementUrl = null,
    ): array {
        $resolvedLocale = TallyLocale::normalize($locale);

        $amountPaise = abs((int) ($billContext['amount_paise'] ?? 0));

        $amountFormatted = PaiseFormatter::formatInr($amountPaise, false);

        $billName = (string) ($billContext['bill_name'] ?? 'Account Balance');

        $dueDate = (string) ($billContext['due_date'] ?? now('Asia/Kolkata')->format('Y-m-d'));

        $partyName = (string) ($billContext['party_name'] ?? '');

        $upiUri = null;

        if (
            $upiVpa !== null
            && trim($upiVpa) !== ''
            && $amountPaise > 0
        ) {
            try {
                $upiUri = UpiQrBuilder::buildFromPaise(
                    $upiVpa,
                    $company->name,
                    $amountPaise,
                    "Bill {$billName}",
                    preg_replace('/[^a-zA-Z0-9]/', '', $billName) ?: null
                );
            } catch (Throwable) {
                $upiUri = null;
            }
        }

        $message = trans('tally_sync::app.ageing.reminder-template', [
            'party' => $partyName,
            'company' => $company->name,
            'amount' => $amountFormatted,
            'bill' => $billName,
            'due_date' => $dueDate,
            'url' => $statementUrl ?? ($upiUri ?? ''),
        ], $resolvedLocale);

        if (
            $statementUrl !== null
            && $upiUri !== null
        ) {
            $message .= ' | UPI: '.$upiUri;
        }

        $mobile = isset($billContext['mobile']) ? (string) $billContext['mobile'] : '';

        $waMeUrl = $this->buildWaMeLink($mobile, $message);

        return [
            'message' => $message,
            'upi_uri' => $upiUri,
            'public_pdf_url' => $statementUrl,
            'wa_me_url' => $waMeUrl,
            'locale' => $resolvedLocale,
        ];
    }

    /**
     * Send an instant ad-hoc payment reminder to a single party ledger and record the audit log.
     *
     * @return array<string, mixed>
     */
    public function sendInstantReminder(
        TallyCompany $company,
        string $ledgerGuid,
        string $channel = 'whatsapp_wa_me',
        string $locale = 'hi_Latn',
        ?int $adminId = null,
        ?string $billName = null,
        ?string $upiVpa = null,
        ?string $statementUrl = null,
    ): array {
        $ledger = $this->ledgerRepository
            ->getModel()
            ->newQuery()
            ->where('tally_company_id', $company->id)
            ->where('tally_guid', $ledgerGuid)
            ->firstOrFail();

        $amountPaise = max(0, -PaiseFormatter::fromDecimal((string) $ledger->closing_balance));

        $dueDate = now('Asia/Kolkata')->format('Y-m-d');

        if ($billName !== null) {
            $bill = DB::table('tally_outstanding_bills')
                ->where('tally_company_id', $company->id)
                ->where('ledger_guid', $ledgerGuid)
                ->where('bill_name', $billName)
                ->first();

            if ($bill !== null) {
                $amountPaise = abs(PaiseFormatter::fromDecimal((string) $bill->pending_amount));
                $dueDate = (string) ($bill->due_date ?? $bill->bill_date ?? $dueDate);
            }
        }

        $resolvedUpi = $upiVpa ?? (is_array($company->settings_json) ? ($company->settings_json['upi_vpa'] ?? null) : null);

        $resolvedStatementUrl = $statementUrl ?? $this->buildSignedStatementPdfUrl(
            $company,
            $ledger,
            TallyLocale::normalize($locale)
        );

        $built = $this->buildReminderMessage(
            $company,
            [
                'party_name' => $ledger->name,
                'amount_paise' => $amountPaise,
                'bill_name' => $billName ?? 'Outstanding Balance',
                'due_date' => $dueDate,
                'mobile' => $ledger->mobile ?? $ledger->phone,
            ],
            $locale,
            is_string($resolvedUpi) ? $resolvedUpi : null,
            $resolvedStatementUrl,
        );

        $recipient = $this->resolveRecipient($channel, $ledger);

        $log = $this->communicationLogRepository->create([
            'tally_company_id' => (int) $company->id,
            'dedupe_key' => null,
            'channel' => $channel,
            'message_type' => 'payment_reminder',
            'ledger_guid' => $ledgerGuid,
            'recipient_masked' => $this->maskRecipient($recipient),
            'locale' => $built['locale'],
            'status' => $channel === 'whatsapp_wa_me' ? 'clicked' : 'queued',
            'sent_by_admin_id' => $adminId,
            'sent_at' => $channel === 'whatsapp_wa_me' ? now() : null,
        ]);

        if ($channel !== 'whatsapp_wa_me') {
            $delivery = $this->deliverLoggedReminder((int) $log->id, [
                'company_id' => (int) $company->id,
                'channel' => $channel,
                'locale' => $built['locale'],
                'recipient' => $recipient,
                'party_name' => $ledger->name,
                'amount_paise' => $amountPaise,
                'message' => $built['message'],
                'upi_uri' => $built['upi_uri'],
                'statement_url' => $resolvedStatementUrl,
            ]);

            return array_merge($built, [
                'ledger_guid' => $ledgerGuid,
                'party_name' => $ledger->name,
                'log_id' => (int) $log->id,
                'status' => $delivery['status'],
                'provider_ref' => $delivery['provider_ref'] ?? null,
            ]);
        }

        return array_merge($built, [
            'ledger_guid' => $ledgerGuid,
            'party_name' => $ledger->name,
            'log_id' => (int) $log->id,
            'status' => 'clicked',
            'provider_ref' => null,
        ]);
    }

    /**
     * Dispatch instant payment reminders across multiple selected debtor ledgers.
     *
     * @param  array<int, string>  $ledgerGuids
     * @return array<int, array<string, mixed>>
     */
    public function sendBulkReminders(
        TallyCompany $company,
        array $ledgerGuids,
        string $channel = 'whatsapp_wa_me',
        string $locale = 'hi_Latn',
        ?int $adminId = null,
        ?string $upiVpa = null,
    ): array {
        $results = [];

        foreach (array_values(array_unique($ledgerGuids)) as $guid) {
            $results[] = $this->sendInstantReminder(
                $company,
                $guid,
                $channel,
                $locale,
                $adminId,
                null,
                $upiVpa,
            );
        }

        return $results;
    }

    /**
     * Deliver a previously logged reminder via email or TallyNotifierContract and update log status.
     *
     * @param  array<string, mixed>  $payload
     * @return array{status: string, provider_ref: string|null, error_code: string|null}
     */
    public function deliverLoggedReminder(int $communicationLogId, array $payload): array
    {
        $channel = (string) ($payload['channel'] ?? 'email');

        $recipient = isset($payload['recipient']) ? trim((string) $payload['recipient']) : '';

        $status = 'sent';

        $providerRef = null;

        $errorCode = null;

        try {
            if ($channel === 'email') {
                if (
                    $recipient === ''
                    || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false
                ) {
                    $status = 'failed';
                    $errorCode = 'missing_email';
                } else {
                    Mail::to($recipient)->send(new TallyNotificationMail(
                        'Payment Reminder - '.(string) ($payload['party_name'] ?? 'Invoice Due'),
                        (string) ($payload['message'] ?? '')
                    ));
                }
            } else {
                $result = $this->notifier->sendReminder($payload);

                $status = (string) ($result['status'] ?? 'sent');

                if ($status === 'skipped') {
                    $status = 'sent';
                }

                $providerRef = isset($result['provider_ref']) ? (string) $result['provider_ref'] : null;

                $errorCode = isset($result['error_code']) ? (string) $result['error_code'] : null;
            }
        } catch (Throwable) {
            $status = 'failed';
            $errorCode = 'delivery_exception';
        }

        $this->communicationLogRepository->update([
            'status' => $status,
            'provider_ref' => $providerRef,
            'error_code' => $errorCode,
            'sent_at' => $status === 'sent' ? now() : null,
        ], $communicationLogId);

        return [
            'status' => $status,
            'provider_ref' => $providerRef,
            'error_code' => $errorCode,
        ];
    }

    /**
     * Compute the deterministic SHA-256 deduplication key for a scheduled bill reminder.
     */
    public function computeDedupeKey(
        int $ruleId,
        string $ledgerGuid,
        string $billKeyHash,
        string $scheduledDate,
    ): string {
        return hash('sha256', "{$ruleId}|{$ledgerGuid}|{$billKeyHash}|{$scheduledDate}");
    }

    /**
     * Mask a phone number or email address for PII-safe persistence in communication logs.
     */
    public function maskRecipient(?string $recipient): ?string
    {
        if (
            $recipient === null
            || trim($recipient) === ''
        ) {
            return null;
        }

        $clean = trim($recipient);

        if (str_contains($clean, '@')) {
            [$local, $domain] = explode('@', $clean, 2);

            $maskedLocal = strlen($local) <= 2
                ? str_repeat('*', strlen($local))
                : substr($local, 0, 2).str_repeat('*', max(2, strlen($local) - 2));

            return "{$maskedLocal}@{$domain}";
        }

        $digits = preg_replace('/[^0-9]/', '', $clean);

        if (strlen((string) $digits) <= 4) {
            return '****';
        }

        return str_repeat('*', strlen((string) $digits) - 4).substr((string) $digits, -4);
    }

    /**
     * Fetch receivable outstanding bills matching a reminder rule scope.
     */
    protected function fetchMatchingReceivableBills(TallyReminderRule $rule): Collection
    {
        $query = DB::table('tally_outstanding_bills')
            ->where('tally_company_id', $rule->tally_company_id)
            ->where('bill_type', 'receivable');

        if (
            $rule->scope_type === 'party'
            && is_string($rule->scope_value)
            && $rule->scope_value !== ''
        ) {
            $query->where('ledger_guid', $rule->scope_value);
        } elseif (
            $rule->scope_type === 'ledger_group'
            && is_string($rule->scope_value)
            && $rule->scope_value !== ''
        ) {
            $query->where('party_group', $rule->scope_value);
        }

        return $query->orderBy('id')->get();
    }

    /**
     * Determine whether a bill triggers on the evaluation date under the rule cadence and offset.
     */
    protected function isBillDueForRule(TallyReminderRule $rule, object $bill, Carbon $todayIst): bool
    {
        $dateString = $bill->due_date ?? $bill->bill_date;

        if ($dateString === null) {
            return false;
        }

        $dueDate = Carbon::parse((string) $dateString, 'Asia/Kolkata')->startOfDay();

        $today = $todayIst->copy()->startOfDay();

        $offset = (int) $rule->offset_days;

        return match ((string) $rule->cadence) {
            'on_due' => $today->isSameDay($dueDate),
            'before_due' => $dueDate->copy()->subDays(abs($offset))->isSameDay($today),
            'after_due' => $today->gte($dueDate->copy()->addDays(abs($offset))),
            'daily' => $today->gte($dueDate->copy()->addDays(max(0, $offset))),
            'weekly' => $today->gte($dueDate) && ((int) $dueDate->diffInDays($today) % 7 === 0),
            'monthly' => $today->gte($dueDate) && $today->day === $dueDate->day,
            default => false,
        };
    }

    /**
     * Verify whether a bill has already been paid by a synced non-cancelled, non-optional receipt.
     */
    protected function isBillSettledBySyncedReceipt(
        int $companyId,
        object $bill,
        ?TallyLedger $ledger,
        int $dueAmountPaise,
    ): bool {
        if (
            $ledger instanceof TallyLedger
            && PaiseFormatter::fromDecimal((string) $ledger->closing_balance) >= 0
        ) {
            return true;
        }

        $receiptEntries = DB::table('tally_voucher_ledger_entries as tvle')
            ->join('tally_vouchers as tv', 'tv.id', '=', 'tvle.tally_voucher_id')
            ->select(['tvle.signed_amount', 'tvle.bill_allocations_json', 'tv.voucher_date'])
            ->where('tv.tally_company_id', $companyId)
            ->where('tv.voucher_type_parent', 'receipt')
            ->where('tv.is_cancelled', false)
            ->where('tv.is_optional', false)
            ->whereNull('tv.deleted_in_tally_at')
            ->where('tvle.ledger_guid', (string) $bill->ledger_guid)
            ->when($bill->bill_date !== null, static function ($query) use ($bill): void {
                $query->where('tv.voucher_date', '>=', $bill->bill_date);
            })
            ->get();

        $allocatedPaise = 0;

        $billNameLower = strtolower(trim((string) $bill->bill_name));

        foreach ($receiptEntries as $entry) {
            $allocations = is_string($entry->bill_allocations_json)
                ? json_decode($entry->bill_allocations_json, true)
                : null;

            if (! is_array($allocations)) {
                continue;
            }

            foreach ($allocations as $allocation) {
                if (! is_array($allocation)) {
                    continue;
                }

                $allocName = strtolower(trim((string) ($allocation['bill_name'] ?? $allocation['name'] ?? '')));

                if ($allocName !== $billNameLower) {
                    continue;
                }

                $allocAmount = array_key_exists('amount_paise', $allocation)
                    ? abs((int) $allocation['amount_paise'])
                    : abs(PaiseFormatter::fromDecimal((string) ($allocation['amount'] ?? '0')));

                $allocatedPaise += $allocAmount;
            }
        }

        return $allocatedPaise >= $dueAmountPaise;
    }

    /**
     * Resolve the recipient contact address matching the reminder transport channel.
     */
    protected function resolveRecipient(string $channel, ?TallyLedger $ledger): ?string
    {
        if (! $ledger instanceof TallyLedger) {
            return null;
        }

        if ($channel === 'email') {
            return $ledger->email;
        }

        return $ledger->mobile ?? $ledger->phone;
    }

    /**
     * Build a 72-hour signed public statement PDF URL accessible without admin authentication.
     */
    protected function buildSignedStatementPdfUrl(TallyCompany $company, TallyLedger $ledger, string $locale): ?string
    {
        try {
            return URL::temporarySignedRoute(
                'tally_sync.api.public_pdf',
                now()->addHours(72),
                [
                    'type' => 'statement',
                    'id' => (int) $ledger->id,
                    'company_id' => (int) $company->id,
                    'locale' => $locale,
                ]
            );
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Build a click-to-chat WhatsApp wa.me deep link for an Indian or E.164 mobile number.
     */
    protected function buildWaMeLink(string $phone, string $message): ?string
    {
        $digits = preg_replace('/[^0-9]/', '', $phone);

        if (
            ! is_string($digits)
            || strlen($digits) < 10
        ) {
            return null;
        }

        if (strlen($digits) === 10) {
            $digits = '91'.$digits;
        }

        return 'https://wa.me/'.$digits.'?text='.rawurlencode($message);
    }
}
