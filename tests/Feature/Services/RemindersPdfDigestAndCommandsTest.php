<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use OpenTally\BagistoTallySync\Events\TallyAgentOffline;
use OpenTally\BagistoTallySync\Jobs\GenerateOwnerDigestJob;
use OpenTally\BagistoTallySync\Jobs\SendScheduledRemindersJob;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyCommunicationLog;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyLedger;
use OpenTally\BagistoTallySync\Models\TallyOutboxJob;
use OpenTally\BagistoTallySync\Models\TallyOutstandingBill;
use OpenTally\BagistoTallySync\Models\TallyPairingCode;
use OpenTally\BagistoTallySync\Models\TallyReminderRule;
use OpenTally\BagistoTallySync\Models\TallySyncRun;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use OpenTally\BagistoTallySync\Models\TallyVoucherLedgerEntry;
use OpenTally\BagistoTallySync\Models\TallyVoucherLine;
use OpenTally\BagistoTallySync\Services\DigestService;
use OpenTally\BagistoTallySync\Services\PdfRendererService;
use OpenTally\BagistoTallySync\Services\ReminderService;

beforeEach(function () {
    Cache::flush();
    Storage::fake('private');
    config()->set('tally-sync.backup_disk', 'private');
});

// ============================================================================
// Reminder Deterministic Dedupe Zero-Spam And Auto-Stop On Synced Receipt
// ============================================================================

it('deduplicates scheduled reminders via insertOrIgnore and auto-stops bills paid by synced receipts', function () {
    Queue::fake();
    TallyReminderRule::query()->update(['is_enabled' => false]);

    $paired = $this->pairTestAgent();

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);
    $company->update(['settings_json' => ['upi_vpa' => 'merchant@icici']]);

    TallyLedger::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'led-unpaid',
        'name' => 'Sunrise Builders',
        'parent_group' => 'Sundry Debtors',
        'primary_group' => 'sundry_debtors',
        'mobile' => '9829011223',
        'closing_balance' => '-10000.00',
    ]);

    TallyLedger::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'led-paid',
        'name' => 'Settled Hardware',
        'parent_group' => 'Sundry Debtors',
        'primary_group' => 'sundry_debtors',
        'mobile' => '9829044556',
        'closing_balance' => '-5000.00',
    ]);

    TallyOutstandingBill::create([
        'tally_company_id' => $company->id,
        'bill_key_hash' => hash('sha256', 'unpaid-bill-key'),
        'ledger_guid' => 'led-unpaid',
        'party_name' => 'Sunrise Builders',
        'bill_name' => 'INV-UNPAID-1',
        'bill_date' => '2026-05-01',
        'due_date' => '2026-05-15',
        'bill_type' => 'receivable',
        'opening_amount' => '-10000.00',
        'pending_amount' => '-10000.00',
        'is_debit' => true,
        'snapshot_batch_id' => 'snap-rem-1',
    ]);

    TallyOutstandingBill::create([
        'tally_company_id' => $company->id,
        'bill_key_hash' => hash('sha256', 'paid-bill-key'),
        'ledger_guid' => 'led-paid',
        'party_name' => 'Settled Hardware',
        'bill_name' => 'INV-PAID-1',
        'bill_date' => '2026-05-01',
        'due_date' => '2026-05-15',
        'bill_type' => 'receivable',
        'opening_amount' => '-5000.00',
        'pending_amount' => '-5000.00',
        'is_debit' => true,
        'snapshot_batch_id' => 'snap-rem-1',
    ]);

    $receipt = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'vch-rcpt-settled',
        'voucher_type' => 'Receipt',
        'voucher_type_parent' => 'receipt',
        'voucher_number' => 'RCPT-001',
        'voucher_date' => '2026-05-18',
        'party_ledger_guid' => 'led-paid',
        'party_name' => 'Settled Hardware',
        'total_amount' => '5000.00',
    ]);

    TallyVoucherLedgerEntry::create([
        'tally_company_id' => $company->id,
        'tally_voucher_id' => $receipt->id,
        'entry_index' => 0,
        'ledger_guid' => 'led-paid',
        'ledger_name' => 'Settled Hardware',
        'is_party_ledger' => true,
        'is_debit' => false,
        'signed_amount' => '5000.00',
        'bill_allocations_json' => [
            ['bill_name' => 'INV-PAID-1', 'amount_paise' => 500000],
        ],
    ]);

    TallyReminderRule::create([
        'tally_company_id' => $company->id,
        'name' => 'Overdue 3 Days',
        'scope_type' => 'all_debtors',
        'channel' => 'whatsapp_cloud',
        'cadence' => 'after_due',
        'offset_days' => 3,
        'send_time_ist' => '10:00',
        'min_overdue_amount' => '1000.00',
        'template_locale' => 'hi_Latn',
        'auto_stop_on_paid' => true,
        'is_enabled' => true,
    ]);

    $service = app(ReminderService::class);

    $evalTime = Carbon::create(2026, 5, 20, 10, 30, 0, 'Asia/Kolkata');

    $firstRun = $service->evaluateAndDispatchDueRules($evalTime);

    expect($firstRun['rules_evaluated'])->toBe(1)
        ->and($firstRun['reminders_queued'])->toBe(1)
        ->and($firstRun['skipped_paid'])->toBe(1)
        ->and($firstRun['skipped_duplicate'])->toBe(0);

    Queue::assertPushed(SendScheduledRemindersJob::class, 1);

    $secondRun = $service->evaluateAndDispatchDueRules($evalTime->copy()->addMinutes(15));

    expect($secondRun['reminders_queued'])->toBe(0)
        ->and($secondRun['skipped_duplicate'])->toBe(1);

    Queue::assertPushed(SendScheduledRemindersJob::class, 1);

    $instant = $service->sendInstantReminder($company, 'led-unpaid', 'whatsapp_wa_me', 'hi_Latn');

    expect($instant['wa_me_url'])->toStartWith('https://wa.me/919829011223?text=')
        ->and($instant['upi_uri'])->toStartWith('upi://pay?')
        ->and($instant['message'])->toContain('Sunrise Builders');
});

// ============================================================================
// DomPDF (en/hi_Latn), mPDF (hi_IN Devanagari), Thermal Slips, And Digests
// ============================================================================

it('renders valid PDF documents via DomPDF for en/hi_Latn and mPDF for hi_IN plus thermal slips and digests', function () {
    $paired = $this->pairTestAgent();

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);
    $company->update(['settings_json' => ['upi_vpa' => 'merchant@icici']]);

    $voucher = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'vch-pdf-001',
        'voucher_type' => 'Sales',
        'voucher_type_parent' => 'sales',
        'voucher_number' => 'INV-PDF-001',
        'voucher_date' => '2026-05-20',
        'party_name' => 'Sharma Hardware',
        'taxable_amount' => '1000.00',
        'tax_amount' => '180.00',
        'total_amount' => '1180.00',
        'is_optional' => true,
    ]);

    TallyVoucherLine::create([
        'tally_company_id' => $company->id,
        'tally_voucher_id' => $voucher->id,
        'line_index' => 0,
        'stock_item_name' => 'SS Mortise Handle',
        'hsn_code' => '83024110',
        'unit' => 'NOS',
        'billed_qty' => '2.0000',
        'rate' => '500.0000',
        'gst_rate' => '18.00',
        'amount' => '1000.00',
    ]);

    $ledger = TallyLedger::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'led-pdf-001',
        'name' => 'Sharma Hardware',
        'primary_group' => 'sundry_debtors',
        'opening_balance' => '-1000.00',
        'closing_balance' => '-2180.00',
    ]);

    $pdfService = app(PdfRendererService::class);

    $classicPdf = $pdfService->renderInvoicePdf($company, $voucher, 'classic', 'en');
    $modernPdf = $pdfService->renderInvoicePdf($company, $voucher, 'modern', 'hi_Latn');
    $hindiPdf = $pdfService->renderInvoicePdf($company, $voucher, 'simple', 'hi_IN');
    $statementPdf = $pdfService->renderLedgerStatementPdf($company, $ledger, ['entries' => []], 'en');
    $recoveryCardPdf = $pdfService->renderRecoveryCardPdf($company, 'OTBK-7K4M-9P2Q-R8V3-X5W2-H6N9', '0123456789abcdef', 'en');
    $thermal80 = $pdfService->renderThermalHtml($company, $voucher, 80, 'en');
    $thermal58 = $pdfService->renderThermalHtml($company, $voucher, 58, 'hi_Latn');

    expect(substr($classicPdf, 0, 5))->toBe('%PDF-')
        ->and(substr($modernPdf, 0, 5))->toBe('%PDF-')
        ->and(substr($hindiPdf, 0, 5))->toBe('%PDF-')
        ->and(substr($statementPdf, 0, 5))->toBe('%PDF-')
        ->and(substr($recoveryCardPdf, 0, 5))->toBe('%PDF-')
        ->and($thermal80)->toContain('width: 80mm')
        ->and($thermal80)->toContain('data:image/svg+xml;base64,')
        ->and($thermal58)->toContain('width: 58mm');

    $digestService = app(DigestService::class);

    $daily1 = $digestService->sendDailyDigest($company, '2026-05-20', 'hi_Latn');
    $daily2 = $digestService->sendDailyDigest($company, '2026-05-20', 'hi_Latn');

    expect($daily1['status'])->toBe('sent')
        ->and($daily2['status'])->toBe('duplicate_skipped');

    $monthly = $digestService->generateMonthlyBusinessReport($company, 2026, 5, 'en');

    expect($monthly['bytes'])->toBeGreaterThan(500)
        ->and(Storage::disk('private')->exists($monthly['storage_path']))->toBeTrue();
});

// ============================================================================
// All Seven Scheduled Maintenance And Automation Artisan Commands
// ============================================================================

it('executes all seven tally-sync artisan commands cleanly', function () {
    Event::fake([TallyAgentOffline::class]);
    Queue::fake();

    $paired = $this->pairTestAgent();

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $agent = TallyAgent::findOrFail($paired['agent_id']);
    $agent->update([
        'status' => 'online',
        'last_heartbeat_at' => now()->subMinutes(20),
    ]);

    $expiredJob = TallyOutboxJob::create([
        'tally_company_id' => $company->id,
        'idempotency_key' => 'cmd-expired-lease-test',
        'entity_type' => 'sales',
        'posting_mode' => 'optional',
        'payload_json' => ['test' => true],
        'status' => 'leased',
        'lease_token' => 'expired-token',
        'leased_by_agent_id' => $agent->id,
        'leased_until' => now()->subMinutes(5),
    ]);

    $oldRun1 = TallySyncRun::create([
        'tally_company_id' => $company->id,
        'tally_agent_id' => $agent->id,
        'idempotency_key' => 'old-run-1',
        'payload_hash' => str_repeat('1', 64),
        'run_type' => 'masters',
        'status' => 'completed',
    ]);

    $latestRun1 = TallySyncRun::create([
        'tally_company_id' => $company->id,
        'tally_agent_id' => $agent->id,
        'idempotency_key' => 'latest-run-1',
        'payload_hash' => str_repeat('2', 64),
        'run_type' => 'masters',
        'status' => 'completed',
    ]);

    DB::table('tally_sync_runs')
        ->where('id', $oldRun1->id)
        ->update(['created_at' => now()->subDays(45), 'updated_at' => now()->subDays(45)]);

    DB::table('tally_sync_runs')
        ->where('id', $latestRun1->id)
        ->update(['created_at' => now()->subDays(40), 'updated_at' => now()->subDays(40)]);

    TallyPairingCode::create([
        'code_hash' => str_repeat('9', 64),
        'expires_at' => now()->subDays(10),
    ]);

    expect(Artisan::call('tally-sync:check-heartbeats'))->toBe(0);

    expect($agent->fresh()->status)->toBe('offline')
        ->and($expiredJob->fresh()->status)->toBe('verifying');

    Event::assertDispatched(TallyAgentOffline::class);

    expect(Artisan::call('tally-sync:dispatch-reminders'))->toBe(0)
        ->and(Artisan::call('tally-sync:send-daily-digest', ['--company' => (string) $company->id]))->toBe(0)
        ->and(Artisan::call('tally-sync:generate-monthly-report', ['--company' => (string) $company->id, '--month' => '2026-05']))->toBe(0)
        ->and(Artisan::call('tally-sync:prune-logs', ['--days' => '30']))->toBe(0)
        ->and(Artisan::call('tally-sync:prune-backups', ['--company' => (string) $company->id]))->toBe(0)
        ->and(Artisan::call('tally-sync:verify-backups', ['--company' => (string) $company->id]))->toBe(0);

    Queue::assertPushed(GenerateOwnerDigestJob::class, 2);

    expect(TallySyncRun::where('tally_company_id', $company->id)->count())->toBe(1)
        ->and(TallyPairingCode::where('code_hash', str_repeat('9', 64))->exists())->toBeFalse()
        ->and(TallyCommunicationLog::query()->count())->toBeGreaterThanOrEqual(0);
});
