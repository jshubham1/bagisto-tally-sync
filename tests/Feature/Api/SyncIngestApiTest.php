<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use OpenTally\BagistoTallySync\Http\Middleware\CheckCompanyPermission;
use OpenTally\BagistoTallySync\Jobs\ApplyStockSyncJob;
use OpenTally\BagistoTallySync\Jobs\DispatchVoucherAlertsJob;
use OpenTally\BagistoTallySync\Models\TallyBackupSnapshot;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use OpenTally\BagistoTallySync\Models\TallyLedger;
use OpenTally\BagistoTallySync\Models\TallyOutstandingBill;
use OpenTally\BagistoTallySync\Models\TallyReportSnapshot;
use OpenTally\BagistoTallySync\Models\TallyStockItem;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use OpenTally\BagistoTallySync\Support\TallyLocale;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

beforeEach(function () {
    Cache::flush();
    TallyLocale::reset();
    app()->setLocale('en');
});

// ============================================================================
// Company Registration And Automatic Owner RBAC Seeding
// ============================================================================

it('registers a company and auto-seeds owner access for the pairing admin', function () {
    $customRole = Role::factory()->create([
        'permission_type' => 'custom',
        'permissions' => ['tally_sync', 'tally_sync.dashboard', 'tally_sync.preferences'],
    ]);

    $ownerAdmin = Admin::factory()->create([
        'role_id' => $customRole->id,
        'status' => 1,
    ]);

    $paired = $this->pairTestAgent((int) $ownerAdmin->id);

    $company = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'company_guid' => 'guid-owner-seed-01',
        'company_number' => '100001',
        'books_from' => '2026-04-01',
    ]);

    $expectedHash = hash('sha256', 'guid-owner-seed-01|100001|2026-04-01');

    expect($company['identity_hash'])->toBe($expectedHash)
        ->and($company['write_policy']['default_posting_mode'])->toBe('optional');

    $access = TallyCompanyUserAccess::where('tally_company_id', $company['tally_company_id'])
        ->where('admin_id', $ownerAdmin->id)
        ->first();

    expect($access)->not->toBeNull()
        ->and($access->role_preset)->toBe('owner')
        ->and($access->can_view_pnl)->toBeTrue()
        ->and($access->can_manage_backups)->toBeTrue()
        ->and($access->can_approve_vouchers)->toBeTrue();
});

// ============================================================================
// Masters Ingest, Chunk Completeness, And Idempotency Conflict
// ============================================================================

it('ingests masters transactionally, verifies chunk completeness, and enforces idempotency conflict', function () {
    Queue::fake();

    $paired = $this->pairTestAgent();

    $company = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $companyId = $company['tally_company_id'];

    $batchId = 'mst-batch-'.bin2hex(random_bytes(4));

    $chunk1Payload = [
        'tally_company_id' => $companyId,
        'sync_batch_id' => $batchId,
        'chunk_index' => 1,
        'total_chunks' => 2,
        'alter_id_from' => 1,
        'alter_id_to' => 250,
        'ledgers' => [
            [
                'tally_guid' => 'led-001',
                'master_id' => 101,
                'alter_id' => 250,
                'name' => 'Sharma Builders',
                'parent_group' => 'Sundry Debtors',
                'primary_group' => 'sundry_debtors',
                'gstin' => '',
                'opening_balance_paise' => -150000,
                'closing_balance_paise' => -275050,
            ],
        ],
    ];

    $chunk1Idemp = 'idemp-mst-1-'.bin2hex(random_bytes(4));

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/masters',
        $chunk1Payload,
        $paired['device_token'],
        $paired['hmac_secret'],
        $chunk1Idemp,
        true,
    )->assertOk()
        ->assertJsonPath('batch_complete', false)
        ->assertJsonPath('missing_chunks', [0])
        ->assertJsonPath('cursor_advanced', false)
        ->assertJsonPath('last_master_alter_id', 0);

    $ledger = TallyLedger::where('tally_company_id', $companyId)
        ->where('tally_guid', 'led-001')
        ->firstOrFail();

    expect($ledger->gstin)->toBeNull()
        ->and($ledger->closing_balance)->toBe('-2750.50');

    $chunk0Payload = [
        'tally_company_id' => $companyId,
        'sync_batch_id' => $batchId,
        'chunk_index' => 0,
        'total_chunks' => 2,
        'alter_id_from' => 1,
        'alter_id_to' => 250,
        'units' => [['symbol' => 'PCS', 'formal_name' => 'Pieces']],
        'voucher_types' => [['name' => 'Sales', 'numbering' => 'Automatic']],
        'stock_groups' => [['tally_guid' => 'sg-001', 'name' => 'Door Hardware', 'hsn_code' => '8302', 'gst_rate' => 18]],
        'godowns' => [['tally_guid' => 'gd-001', 'name' => 'Main Showroom']],
        'stock_items' => [
            [
                'tally_guid' => 'si-001',
                'master_id' => 201,
                'alter_id' => 240,
                'name' => 'SS Mortise Handle 8 Inch',
                'part_no' => 'MH-800',
                'hsn_code' => '83024110',
                'gst_rate' => 18,
                'closing_qty' => 42.5,
                'closing_value_paise' => 850000,
            ],
        ],
    ];

    $chunk0Idemp = 'idemp-mst-0-'.bin2hex(random_bytes(4));

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/masters',
        $chunk0Payload,
        $paired['device_token'],
        $paired['hmac_secret'],
        $chunk0Idemp,
        true,
    )->assertOk()
        ->assertJsonPath('batch_complete', true)
        ->assertJsonPath('cursor_advanced', true)
        ->assertJsonPath('last_master_alter_id', 250);

    Queue::assertPushed(ApplyStockSyncJob::class);

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/masters',
        $chunk0Payload,
        $paired['device_token'],
        $paired['hmac_secret'],
        $chunk0Idemp,
        true,
    )->assertOk()
        ->assertJsonPath('idempotent_replay', true);

    $mutatedPayload = $chunk0Payload;
    $mutatedPayload['stock_items'][0]['name'] = 'Mutated Item Name';

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/masters',
        $mutatedPayload,
        $paired['device_token'],
        $paired['hmac_secret'],
        $chunk0Idemp,
        true,
    )->assertStatus(409)
        ->assertJsonPath('error', 'idempotency_conflict');
});

// ============================================================================
// Vouchers Child-Row Pruning, Balances Bill Pruning, Reconcile, And Resurrection
// ============================================================================

it('prunes trailing voucher child rows, settles pruned bills, reconciles shifts, and resurrects on re-upsert', function () {
    Queue::fake();

    $paired = $this->pairTestAgent();

    $company = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $companyId = $company['tally_company_id'];

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/vouchers',
        [
            'tally_company_id' => $companyId,
            'alter_id_to' => 500,
            'vouchers' => [
                [
                    'tally_guid' => 'vch-001',
                    'master_id' => 9001,
                    'alter_id' => 500,
                    'voucher_type' => 'Sales',
                    'voucher_type_parent' => 'sales',
                    'voucher_number' => 'INV-001',
                    'voucher_date' => '2026-05-01',
                    'party_ledger_guid' => 'led-001',
                    'party_name' => 'Sharma Builders',
                    'total_amount_paise' => 1180000,
                    'taxable_amount_paise' => 1000000,
                    'tax_amount_paise' => 180000,
                    'is_invoice' => true,
                    'lines' => [
                        ['stock_item_guid' => 'si-001', 'stock_item_name' => 'Handle A', 'billed_qty' => 2, 'amount_paise' => 500000],
                        ['stock_item_guid' => 'si-002', 'stock_item_name' => 'Handle B', 'billed_qty' => 2, 'amount_paise' => 500000],
                    ],
                    'ledger_entries' => [
                        ['ledger_name' => 'Sharma Builders', 'is_party_ledger' => true, 'is_debit' => true, 'signed_amount_paise' => -1180000],
                        ['ledger_name' => 'Sales GST', 'is_debit' => false, 'signed_amount_paise' => 1000000],
                        ['ledger_name' => 'Output IGST 18%', 'is_debit' => false, 'signed_amount_paise' => 180000],
                    ],
                ],
            ],
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-vch-1-'.bin2hex(random_bytes(4)),
    )->assertOk()
        ->assertJsonPath('last_voucher_alter_id', 500);

    Queue::assertPushed(DispatchVoucherAlertsJob::class);

    $voucher = TallyVoucher::where('tally_company_id', $companyId)
        ->where('tally_guid', 'vch-001')
        ->firstOrFail();

    expect($voucher->lines()->count())->toBe(2)
        ->and($voucher->ledgerEntries()->count())->toBe(3);

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/vouchers',
        [
            'tally_company_id' => $companyId,
            'alter_id_to' => 505,
            'vouchers' => [
                [
                    'tally_guid' => 'vch-001',
                    'master_id' => 9001,
                    'alter_id' => 505,
                    'voucher_type' => 'Sales',
                    'voucher_type_parent' => 'sales',
                    'voucher_number' => 'INV-001',
                    'voucher_date' => '2026-05-01',
                    'total_amount_paise' => 590000,
                    'lines' => [
                        ['stock_item_guid' => 'si-001', 'stock_item_name' => 'Handle A', 'billed_qty' => 2, 'amount_paise' => 500000],
                    ],
                    'ledger_entries' => [
                        ['ledger_name' => 'Sharma Builders', 'is_party_ledger' => true, 'is_debit' => true, 'signed_amount_paise' => -590000],
                        ['ledger_name' => 'Sales GST', 'is_debit' => false, 'signed_amount_paise' => 590000],
                    ],
                ],
            ],
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-vch-2-'.bin2hex(random_bytes(4)),
    )->assertOk()
        ->assertJsonPath('rows_deleted', 2);

    expect($voucher->lines()->count())->toBe(1)
        ->and($voucher->ledgerEntries()->count())->toBe(2);

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/balances',
        [
            'tally_company_id' => $companyId,
            'snapshot_batch_id' => 'bill-snap-1',
            'is_final_chunk' => true,
            'bills' => [
                [
                    'ledger_guid' => 'led-001',
                    'party_name' => 'Sharma Builders',
                    'bill_name' => 'INV-001',
                    'bill_date' => '2026-05-01',
                    'due_date' => '2026-05-31',
                    'bill_type' => 'receivable',
                    'opening_amount_paise' => -590000,
                    'pending_amount_paise' => -590000,
                    'is_debit' => true,
                ],
                [
                    'ledger_guid' => 'led-001',
                    'party_name' => 'Sharma Builders',
                    'bill_name' => 'INV-002',
                    'bill_date' => '2026-05-02',
                    'due_date' => '2026-06-01',
                    'bill_type' => 'receivable',
                    'opening_amount_paise' => -300000,
                    'pending_amount_paise' => -300000,
                    'is_debit' => true,
                ],
            ],
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-bal-1-'.bin2hex(random_bytes(4)),
    )->assertOk();

    expect(TallyOutstandingBill::where('tally_company_id', $companyId)->count())->toBe(2);

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/balances',
        [
            'tally_company_id' => $companyId,
            'snapshot_batch_id' => 'bill-snap-2',
            'sync_batch_id' => 'bill-snap-2',
            'chunk_index' => 0,
            'total_chunks' => 2,
            'is_final_chunk' => false,
            'bills' => [
                [
                    'ledger_guid' => 'led-001',
                    'party_name' => 'Sharma Builders',
                    'bill_name' => 'INV-001',
                    'bill_date' => '2026-05-01',
                    'due_date' => '2026-05-31',
                    'bill_type' => 'receivable',
                    'opening_amount_paise' => -590000,
                    'pending_amount_paise' => -590000,
                    'is_debit' => true,
                ],
            ],
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-bal-2a-'.bin2hex(random_bytes(4)),
    )->assertOk()
        ->assertJsonPath('pruned_settled_bills', 0);

    expect(TallyOutstandingBill::where('tally_company_id', $companyId)->count())->toBe(2);

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/balances',
        [
            'tally_company_id' => $companyId,
            'snapshot_batch_id' => 'bill-snap-2',
            'sync_batch_id' => 'bill-snap-2',
            'chunk_index' => 1,
            'total_chunks' => 2,
            'is_final_chunk' => true,
            'bills' => [],
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-bal-2b-'.bin2hex(random_bytes(4)),
    )->assertOk()
        ->assertJsonPath('pruned_settled_bills', 1);

    expect(TallyOutstandingBill::where('tally_company_id', $companyId)->pluck('bill_name')->all())->toBe(['INV-001']);

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/reconcile',
        [
            'tally_company_id' => $companyId,
            'voucher_number_patches' => [
                ['tally_guid' => 'vch-001', 'voucher_number' => 'INV-001-SHIFTED', 'alter_id' => 506],
            ],
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-rec-1-'.bin2hex(random_bytes(4)),
    )->assertOk()
        ->assertJsonPath('patched_voucher_numbers', 1);

    $voucher->refresh();
    expect($voucher->voucher_number)->toBe('INV-001-SHIFTED');

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/reconcile',
        [
            'tally_company_id' => $companyId,
            'deleted_voucher_guids' => ['vch-001'],
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-rec-2-'.bin2hex(random_bytes(4)),
    )->assertOk()
        ->assertJsonPath('rows_deleted', 1);

    $voucher->refresh();
    expect($voucher->deleted_in_tally_at)->not->toBeNull();

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/vouchers',
        [
            'tally_company_id' => $companyId,
            'alter_id_to' => 510,
            'reset_cursor' => true,
            'vouchers' => [
                [
                    'tally_guid' => 'vch-001',
                    'master_id' => 9001,
                    'alter_id' => 510,
                    'voucher_type' => 'Sales',
                    'voucher_type_parent' => 'sales',
                    'voucher_number' => 'INV-001-RESTORED',
                    'voucher_date' => '2026-05-01',
                    'total_amount_paise' => 590000,
                ],
            ],
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-vch-restore-'.bin2hex(random_bytes(4)),
    )->assertOk();

    $voucher->refresh();
    expect($voucher->deleted_in_tally_at)->toBeNull()
        ->and($voucher->voucher_number)->toBe('INV-001-RESTORED');
});

// ============================================================================
// Authoritative Report Snapshots And Allowlist Guard
// ============================================================================

it('upserts allowlisted tally report snapshots and rejects unknown report types', function () {
    $paired = $this->pairTestAgent();

    $company = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $companyId = $company['tally_company_id'];

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/reports',
        [
            'tally_company_id' => $companyId,
            'reports' => [
                [
                    'report_type' => 'profit_and_loss',
                    'period_from' => '2026-04-01',
                    'period_to' => '2027-03-31',
                    'alt_mst_id' => 10,
                    'alt_vch_id' => 25,
                    'is_balanced' => true,
                    'payload' => ['net_profit_paise' => 4500000],
                ],
            ],
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-rpt-1-'.bin2hex(random_bytes(4)),
    )->assertOk()
        ->assertJsonPath('rows_upserted', 1);

    $snapshot = TallyReportSnapshot::where('tally_company_id', $companyId)
        ->where('report_type', 'profit_and_loss')
        ->first();

    expect($snapshot)->not->toBeNull()
        ->and($snapshot->is_balanced)->toBeTrue();

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/reports',
        [
            'tally_company_id' => $companyId,
            'reports' => [
                [
                    'report_type' => 'unsupported_custom_dump',
                    'period_from' => '2026-04-01',
                    'period_to' => '2027-03-31',
                    'payload' => [],
                ],
            ],
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-rpt-bad-'.bin2hex(random_bytes(4)),
    )->assertStatus(422);
});

// ============================================================================
// Scoped Locale Middleware, Company RBAC Middleware, And Backup Orphan Guard
// ============================================================================

it('preserves app locale en in hinglish mode while switching hi_IN natively and enforcing fail-closed rbac', function () {
    $superAdmin = $this->loginAsAdmin();

    $this->postJson(route('admin.tally_sync.preferences.locale'), [
        'ui_locale' => 'hi_Latn',
    ])->assertOk()
        ->assertJsonPath('app_locale', 'en')
        ->assertJsonPath('tally_locale', 'hi_Latn');

    $this->getJson(route('admin.tally_sync.dashboard.index'))
        ->assertOk()
        ->assertJsonPath('app_locale', 'en')
        ->assertJsonPath('tally_locale', 'hi_Latn')
        ->assertJsonPath('title', 'Tally Live Hisab-Kitab');

    $this->postJson(route('admin.tally_sync.preferences.locale'), [
        'ui_locale' => 'hi_IN',
    ])->assertOk()
        ->assertJsonPath('app_locale', 'hi_IN')
        ->assertJsonPath('tally_locale', 'hi_IN');

    $this->getJson(route('admin.tally_sync.dashboard.index'))
        ->assertOk()
        ->assertJsonPath('app_locale', 'hi_IN')
        ->assertJsonPath('tally_locale', 'hi_IN')
        ->assertJsonPath('title', 'टैली लाइव हिसाब-किताब');

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $company = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $companyId = $company['tally_company_id'];

    Route::get('/_test/tally-company/{companyId}/pnl', fn () => response()->json(['ok' => true]))
        ->middleware(['web', 'admin', CheckCompanyPermission::class.':can_view_pnl'])
        ->name('admin.tally_sync.reports.show');

    $this->getJson("/_test/tally-company/{$companyId}/pnl")->assertOk();

    $customRole = Role::factory()->create([
        'permission_type' => 'custom',
        'permissions' => ['tally_sync', 'tally_sync.dashboard', 'tally_sync.reports'],
    ]);

    $unmappedStaff = Admin::factory()->create([
        'role_id' => $customRole->id,
        'status' => 1,
    ]);

    $this->actingAs($unmappedStaff, 'admin')
        ->getJson("/_test/tally-company/{$companyId}/pnl")
        ->assertStatus(403);

    TallyCompanyUserAccess::create([
        'tally_company_id' => $companyId,
        'admin_id' => $unmappedStaff->id,
        'role_preset' => 'accountant',
        'can_view_pnl' => true,
    ]);

    $this->actingAs($unmappedStaff, 'admin')
        ->getJson("/_test/tally-company/{$companyId}/pnl")
        ->assertOk();

    $companyModel = TallyCompany::findOrFail($companyId);

    TallyBackupSnapshot::create([
        'tally_company_id' => $companyModel->id,
        'backup_uuid' => '22222222-3333-4444-5555-666666666666',
        'status' => 'verified',
        'snapshot_method' => 'quiescent_verified',
        'retention_tier' => 'daily',
        'storage_disk' => 'private',
        'storage_path' => 'tally-backups/test.otbak',
        'upload_mode' => 'relay',
        'chunk_size_bytes' => 8388608,
        'total_chunks' => 1,
        'company_folder_number' => '100001',
        'key_fingerprint' => '0123456789abcdef',
    ]);

    expect(fn () => $companyModel->delete())->toThrow(RuntimeException::class);

    $stockItem = TallyStockItem::create([
        'tally_company_id' => $companyModel->id,
        'tally_guid' => 'pg-empty-string-test',
        'name' => 'PG Normalization Check',
        'part_no' => '',
        'hsn_code' => '',
    ]);

    expect($stockItem->part_no)->toBeNull()
        ->and($stockItem->hsn_code)->toBeNull();
});
