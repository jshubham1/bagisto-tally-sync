<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenTally\BagistoTallySync\Console\Commands\SeedDemoCompanyCommand;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyBackupSnapshot;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use OpenTally\BagistoTallySync\Models\TallyGodown;
use OpenTally\BagistoTallySync\Models\TallyLedger;
use OpenTally\BagistoTallySync\Models\TallyOutstandingBill;
use OpenTally\BagistoTallySync\Models\TallyQuotation;
use OpenTally\BagistoTallySync\Models\TallyReminderRule;
use OpenTally\BagistoTallySync\Models\TallyReportSnapshot;
use OpenTally\BagistoTallySync\Models\TallyStockGroup;
use OpenTally\BagistoTallySync\Models\TallyStockItem;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use OpenTally\BagistoTallySync\Models\TallyVoucherLedgerEntry;
use OpenTally\BagistoTallySync\Models\TallyVoucherLine;
use OpenTally\BagistoTallySync\Services\AgeingService;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

// ============================================================================
// Sandbox Demo Seeder Idempotency, Hub Rendering, And Clean Purge Lifecycle
// ============================================================================

it('seeds sandbox demo data idempotently, renders all hubs and reports 200 ok with 120+d header, and cleans cleanly', function () {
    Storage::fake('private');

    $superAdmin = $this->loginAsAdmin();

    $staffRole = Role::factory()->create([
        'permission_type' => 'custom',
        'permissions' => ['tally_sync', 'tally_sync.dashboard'],
    ]);

    $extraAdmin = Admin::factory()->create([
        'role_id' => $staffRole->id,
        'status' => 1,
    ]);

    expect(Artisan::call('tally-sync:seed-demo', ['--clean' => true]))->toBe(0);

    expect(Artisan::call('tally-sync:seed-demo'))->toBe(0);

    $company = TallyCompany::query()
        ->where('company_guid', SeedDemoCompanyCommand::DEMO_COMPANY_GUID)
        ->firstOrFail();

    expect($company->is_sandbox)->toBeTrue()
        ->and($company->name)->toBe(SeedDemoCompanyCommand::DEMO_COMPANY_NAME)
        ->and($company->tally_agent_id)->not->toBeNull();

    $agent = TallyAgent::query()->findOrFail($company->tally_agent_id);
    expect($agent->status)->toBe('online');

    expect(TallyGodown::where('tally_company_id', $company->id)->count())->toBe(2)
        ->and(TallyStockGroup::where('tally_company_id', $company->id)->count())->toBe(3)
        ->and(TallyStockItem::where('tally_company_id', $company->id)->count())->toBe(8)
        ->and(TallyStockItem::where('tally_company_id', $company->id)->where('closing_qty', '<', 0)->count())->toBe(1)
        ->and(TallyStockItem::where('tally_company_id', $company->id)->whereColumn('closing_qty', '<=', 'reorder_level')->count())->toBe(4)
        ->and(TallyLedger::where('tally_company_id', $company->id)->count())->toBe(10)
        ->and(TallyVoucher::where('tally_company_id', $company->id)->count())->toBe(8)
        ->and(TallyVoucherLine::where('tally_company_id', $company->id)->count())->toBeGreaterThan(0)
        ->and(TallyVoucherLedgerEntry::where('tally_company_id', $company->id)->count())->toBeGreaterThan(0)
        ->and(TallyOutstandingBill::where('tally_company_id', $company->id)->where('bill_type', 'receivable')->count())->toBe(6)
        ->and(TallyReportSnapshot::where('tally_company_id', $company->id)->where('is_balanced', true)->count())->toBe(4)
        ->and(TallyQuotation::where('tally_company_id', $company->id)->count())->toBe(2)
        ->and(TallyReminderRule::where('tally_company_id', $company->id)->count())->toBe(1)
        ->and(TallyBackupSnapshot::where('tally_company_id', $company->id)->where('status', 'verified')->count())->toBe(1);

    $vouchers = TallyVoucher::where('tally_company_id', $company->id)->get();

    foreach ($vouchers as $voucher) {
        $entries = TallyVoucherLedgerEntry::where('tally_voucher_id', $voucher->id)->get();

        $netPaise = 0;

        foreach ($entries as $entry) {
            $netPaise += PaiseFormatter::fromDecimal((string) $entry->signed_amount);
        }

        expect($netPaise)->toBe(0);
    }

    expect(
        TallyCompanyUserAccess::where('tally_company_id', $company->id)
            ->where('admin_id', $superAdmin->id)
            ->where('role_preset', 'owner')
            ->exists()
    )->toBeTrue()
        ->and(
            TallyCompanyUserAccess::where('tally_company_id', $company->id)
                ->where('admin_id', $extraAdmin->id)
                ->where('role_preset', 'owner')
                ->exists()
        )->toBeTrue();

    $ageing = app(AgeingService::class)->computeAgeing((int) $company->id, 'receivable');
    $horizonParty = collect($ageing['parties'])->firstWhere('ledger_guid', 'ot-demo-led-debtor-1');

    expect($horizonParty)->not->toBeNull()
        ->and($horizonParty['on_account_paise'])->toBe(-1300000)
        ->and($horizonParty['buckets']['not_due'])->toBe(-3000000)
        ->and($horizonParty['buckets']['0_30'])->toBe(-2500000)
        ->and($horizonParty['buckets']['31_60'])->toBe(-2000000)
        ->and($horizonParty['buckets']['61_90'])->toBe(-1500000)
        ->and($horizonParty['buckets']['91_120'])->toBe(-1800000)
        ->and($horizonParty['buckets']['120_plus'])->toBe(-2400000);

    expect(Artisan::call('tally-sync:seed-demo'))->toBe(0);

    expect(TallyCompany::where('company_guid', SeedDemoCompanyCommand::DEMO_COMPANY_GUID)->count())->toBe(1)
        ->and(TallyGodown::where('tally_company_id', $company->id)->count())->toBe(2)
        ->and(TallyStockGroup::where('tally_company_id', $company->id)->count())->toBe(3)
        ->and(TallyStockItem::where('tally_company_id', $company->id)->count())->toBe(8)
        ->and(TallyLedger::where('tally_company_id', $company->id)->count())->toBe(10)
        ->and(TallyVoucher::where('tally_company_id', $company->id)->count())->toBe(8)
        ->and(TallyOutstandingBill::where('tally_company_id', $company->id)->count())->toBe(7)
        ->and(TallyReportSnapshot::where('tally_company_id', $company->id)->count())->toBe(4)
        ->and(TallyQuotation::where('tally_company_id', $company->id)->count())->toBe(2)
        ->and(TallyReminderRule::where('tally_company_id', $company->id)->count())->toBe(1)
        ->and(TallyBackupSnapshot::where('tally_company_id', $company->id)->count())->toBe(1);

    expect(Artisan::call('tally-sync:verify-backups', ['--company' => (string) $company->id]))->toBe(0);

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $company->id,
    ])->assertOk();

    $this->get(route('admin.tally_sync.dashboard.index'))
        ->assertOk()
        ->assertSee('SANDBOX')
        ->assertSee(SeedDemoCompanyCommand::DEMO_COMPANY_NAME);

    $this->get(route('admin.tally_sync.setup.index'))->assertOk();
    $this->get(route('admin.tally_sync.vouchers.index'))->assertOk();
    $this->get(route('admin.tally_sync.vouchers.create'))->assertOk();
    $this->get(route('admin.tally_sync.quotations.index'))->assertOk();
    $this->get(route('admin.tally_sync.approvals.index'))->assertOk();
    $this->get(route('admin.tally_sync.reports.index'))->assertOk();

    foreach (['profit_and_loss', 'balance_sheet', 'trial_balance', 'stock_summary', 'gst_summary'] as $reportSlug) {
        $this->get(route('admin.tally_sync.reports.show', $reportSlug))->assertOk();
    }

    $this->get(route('admin.tally_sync.stock.index'))->assertOk();
    $this->get(route('admin.tally_sync.stock.index', ['tab' => 'godowns']))->assertOk()->assertSee('Main Showroom');
    $this->get(route('admin.tally_sync.stock.index', ['tab' => 'reorder']))->assertOk();
    $this->get(route('admin.tally_sync.parties.index'))->assertOk();

    $this->get(route('admin.tally_sync.receivables.index'))
        ->assertOk()
        ->assertSee('Not Due')
        ->assertSee('0-30d')
        ->assertSee('31-60d')
        ->assertSee('61-90d')
        ->assertSee('91-120d')
        ->assertSee('120+d')
        ->assertDontSee('120-plusd')
        ->assertSee('Horizon Builders &amp; Interiors', false);

    $this->get(route('admin.tally_sync.receivables.index', ['bill_type' => 'payable']))
        ->assertOk()
        ->assertSee('Kaveri Precision Castings Ltd');

    $this->get(route('admin.tally_sync.reminders.index'))
        ->assertOk()
        ->assertSee('Sandbox Overdue 7d WhatsApp Follow-Up');

    $this->get(route('admin.tally_sync.backups.index'))
        ->assertOk()
        ->assertSee('Sandbox Demo Baseline');

    $this->get(route('admin.tally_sync.team_access.index'))->assertOk();

    $backupPath = (string) TallyBackupSnapshot::where('tally_company_id', $company->id)->value('storage_path');
    expect(Storage::disk('private')->exists($backupPath))->toBeTrue();

    expect(Artisan::call('tally-sync:seed-demo', ['--clean' => true]))->toBe(0);

    expect(TallyCompany::where('company_guid', SeedDemoCompanyCommand::DEMO_COMPANY_GUID)->exists())->toBeFalse()
        ->and(TallyAgent::where('id', $agent->id)->exists())->toBeFalse()
        ->and(TallyBackupSnapshot::where('backup_uuid', SeedDemoCompanyCommand::DEMO_BACKUP_UUID)->exists())->toBeFalse()
        ->and(DB::table('tally_stock_items')->where('tally_company_id', $company->id)->count())->toBe(0)
        ->and(DB::table('tally_ledgers')->where('tally_company_id', $company->id)->count())->toBe(0)
        ->and(DB::table('tally_vouchers')->where('tally_company_id', $company->id)->count())->toBe(0)
        ->and(DB::table('tally_outstanding_bills')->where('tally_company_id', $company->id)->count())->toBe(0)
        ->and(DB::table('tally_report_snapshots')->where('tally_company_id', $company->id)->count())->toBe(0)
        ->and(DB::table('tally_quotations')->where('tally_company_id', $company->id)->count())->toBe(0)
        ->and(DB::table('tally_reminder_rules')->where('tally_company_id', $company->id)->count())->toBe(0)
        ->and(DB::table('tally_company_user_access')->where('tally_company_id', $company->id)->count())->toBe(0)
        ->and(Storage::disk('private')->exists($backupPath))->toBeFalse();

    expect(Artisan::call('tally-sync:seed-demo', ['--clean' => true]))->toBe(0);
});

// ============================================================================
// Receivables Ageing Slab Column Formatting For Default And Custom Slabs
// ============================================================================

it('formats ageing slab labels cleanly for not_due, default 120_plus, and custom plus slabs', function () {
    Storage::fake('private');

    $this->loginAsAdmin();

    expect(AgeingService::formatSlabLabel('not_due'))->toBe('Not Due')
        ->and(AgeingService::formatSlabLabel('0_30'))->toBe('0-30d')
        ->and(AgeingService::formatSlabLabel('31_60'))->toBe('31-60d')
        ->and(AgeingService::formatSlabLabel('91_120'))->toBe('91-120d')
        ->and(AgeingService::formatSlabLabel('120_plus'))->toBe('120+d')
        ->and(AgeingService::formatSlabLabel('90_plus'))->toBe('90+d');

    expect(Artisan::call('tally-sync:seed-demo', ['--clean' => true]))->toBe(0);

    expect(Artisan::call('tally-sync:seed-demo'))->toBe(0);

    $company = TallyCompany::where('company_guid', SeedDemoCompanyCommand::DEMO_COMPANY_GUID)->firstOrFail();

    $this->get(route('admin.tally_sync.receivables.index', [
        'company_id' => $company->id,
        'slabs' => '15,45,90',
    ]))
        ->assertOk()
        ->assertSee('0-15d')
        ->assertSee('16-45d')
        ->assertSee('46-90d')
        ->assertSee('90+d')
        ->assertDontSee('90-plusd');

    expect(Artisan::call('tally-sync:seed-demo', ['--clean' => true]))->toBe(0);
});
