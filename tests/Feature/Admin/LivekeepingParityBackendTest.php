<?php

use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use OpenTally\BagistoTallySync\Models\TallyBackupSnapshot;
use OpenTally\BagistoTallySync\Models\TallyCommunicationLog;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use OpenTally\BagistoTallySync\Models\TallyGodown;
use OpenTally\BagistoTallySync\Models\TallyLedger;
use OpenTally\BagistoTallySync\Models\TallyOutstandingBill;
use OpenTally\BagistoTallySync\Models\TallyQuotation;
use OpenTally\BagistoTallySync\Models\TallyReportSnapshot;
use OpenTally\BagistoTallySync\Models\TallyStockItem;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use OpenTally\BagistoTallySync\Models\TallyVoucherLedgerEntry;
use OpenTally\BagistoTallySync\Services\AnalyticsService;
use OpenTally\BagistoTallySync\Services\BackupService;
use OpenTally\BagistoTallySync\Services\DigestService;
use OpenTally\BagistoTallySync\Services\PdfRendererService;
use OpenTally\BagistoTallySync\Services\TallyNotificationMail;
use OpenTally\BagistoTallySync\Support\GstValidator;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

// ============================================================================
// Dashboard Indian FY Switcher Resolution And FyOptions Bounds
// ============================================================================

it('resolves Indian FY cleanly when fy changes despite stale from/to inputs and exposes fyOptions with bounds', function () {
    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $company->id,
    ])->assertOk();

    $analytics = app(AnalyticsService::class);

    $fySwitch = $analytics->resolveIndianFyRange('2025-26', '2026-04-01', '2027-03-31');

    expect($fySwitch)->toBe([
        'from' => '2025-04-01',
        'to' => '2026-03-31',
        'fy_label' => 'FY 2025-26',
    ]);

    $fyModeExplicit = $analytics->resolveIndianFyRange('2024-25', '2026-05-01', '2026-05-31', null, 'fy');

    expect($fyModeExplicit)->toBe([
        'from' => '2024-04-01',
        'to' => '2025-03-31',
        'fy_label' => 'FY 2024-25',
    ]);

    $customMode = $analytics->resolveIndianFyRange('2025-26', '2026-05-01', '2026-05-31', null, 'custom');

    expect($customMode)->toBe([
        'from' => '2026-05-01',
        'to' => '2026-05-31',
        'fy_label' => '2026-05-01 to 2026-05-31',
    ]);

    $statsFy = $this->getJson(route('admin.tally_sync.dashboard.stats', [
        'company_id' => $company->id,
        'fy' => '2025-26',
        'from' => '2026-04-01',
        'to' => '2027-03-31',
    ]))->assertOk();

    $statsFy
        ->assertJsonPath('period.from', '2025-04-01')
        ->assertJsonPath('period.to', '2026-03-31')
        ->assertJsonPath('period.fy_label', 'FY 2025-26')
        ->assertJsonPath('periodMode', 'fy')
        ->assertJsonStructure([
            'fyOptions' => [['value', 'label', 'from', 'to']],
            'periodPresets' => [['key', 'label', 'from', 'to']],
        ]);

    $this->getJson(route('admin.tally_sync.dashboard.stats', [
        'company_id' => $company->id,
        'fy' => '2025-26',
        'from' => '2026-05-01',
        'to' => '2026-05-31',
        'period_mode' => 'custom',
    ]))->assertOk()
        ->assertJsonPath('period.from', '2026-05-01')
        ->assertJsonPath('period.to', '2026-05-31')
        ->assertJsonPath('periodMode', 'custom');
});

// ============================================================================
// Structured Financial Report PDFs, Godown Aggregation, And Running Statement
// ============================================================================

it('renders structured report PDFs without raw JSON pre blocks, aggregates godowns, and computes running statement balances', function () {
    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $company->id,
    ])->assertOk();

    $snapshots = [
        'profit_and_loss' => [
            'rows' => [
                ['name' => 'Purchase Accounts', 'sub_amount' => ['present' => false, 'paise' => 0], 'main_amount' => ['present' => true, 'paise' => -400000]],
                ['name' => 'Direct Expenses', 'sub_amount' => ['present' => false, 'paise' => 0], 'main_amount' => ['present' => true, 'paise' => -50000]],
                ['name' => 'Sales Accounts', 'sub_amount' => ['present' => false, 'paise' => 0], 'main_amount' => ['present' => true, 'paise' => 750000]],
                ['name' => 'Nett Profit', 'sub_amount' => ['present' => false, 'paise' => 0], 'main_amount' => ['present' => true, 'paise' => 300000]],
            ],
        ],
        'balance_sheet' => [
            'rows' => [
                ['name' => 'Capital Account', 'sub_amount' => ['present' => false, 'paise' => 0], 'main_amount' => ['present' => true, 'paise' => 1000000]],
                ['name' => 'Current Assets', 'sub_amount' => ['present' => false, 'paise' => 0], 'main_amount' => ['present' => true, 'paise' => -1000000]],
            ],
        ],
        'trial_balance' => [
            'rows' => [
                [
                    'name' => 'Sales Accounts',
                    'parent' => 'Sales Accounts',
                    'opening_paise' => 0,
                    'debit_totals_paise' => 0,
                    'credit_totals_paise' => 750000,
                    'closing_paise' => 750000,
                ],
                [
                    'name' => 'Cash',
                    'parent' => 'Cash-in-Hand',
                    'opening_paise' => 0,
                    'debit_totals_paise' => -750000,
                    'credit_totals_paise' => 0,
                    'closing_paise' => -750000,
                ],
            ],
            'total_opening_paise' => 0,
            'total_debits_paise' => -750000,
            'total_credits_paise' => 750000,
            'total_closing_diff_paise' => 0,
            'is_balanced' => true,
        ],
        'cash_flow' => [
            'rows' => [
                ['name' => 'Sales Collections', 'sub_amount' => ['present' => true, 'paise' => 500000], 'main_amount' => ['present' => true, 'paise' => 500000]],
            ],
        ],
        'godown_summary' => [
            'rows' => [
                ['name' => 'Main Showroom', 'closing_qty' => 25, 'closing_qty_display' => '25 NOS', 'closing_rate' => 400, 'closing_value' => ['present' => true, 'paise' => 1000000]],
            ],
        ],
        'batch_summary' => [
            'items' => [
                ['name' => 'SS Mortise Lock', 'batch_name' => 'B-2026-01', 'godown_name' => 'Main Showroom', 'mfg_date' => '2026-01-01', 'expiry_date' => '2028-01-01', 'closing_qty' => 15, 'closing_value_paise' => 750000],
            ],
        ],
        'reorder_status' => [
            'rows' => [
                ['name' => 'Door Closer 80kg', 'parent' => 'Closers', 'base_unit' => 'NOS', 'closing_qty' => 2, 'reorder_level' => 10, 'min_order_qty' => 15, 'shortfall' => 8],
            ],
        ],
        'pending_sales_orders' => [
            'rows' => [
                ['name' => 'Brass Hinge 4in', 'closing_qty' => 50, 'closing_qty_display' => '50 PAIR', 'closing_rate' => 200, 'closing_value' => ['present' => true, 'paise' => 1000000]],
            ],
        ],
        'pending_purchase_orders' => [
            'rows' => [
                ['name' => 'Hydraulic Hinge', 'closing_qty' => 30, 'closing_qty_display' => '30 NOS', 'closing_rate' => 150, 'closing_value' => ['present' => true, 'paise' => 450000]],
            ],
        ],
        'cost_centre_summary' => [
            'rows' => [
                ['name' => 'Jaipur Showroom', 'parent' => 'Primary Cost Category', 'opening_balance_paise' => 0, 'closing_balance_paise' => 250000],
            ],
        ],
    ];

    foreach ($snapshots as $type => $payload) {
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);

        TallyReportSnapshot::create([
            'tally_company_id' => $company->id,
            'report_key_hash' => hash('sha256', "{$type}|2026-04-01|2027-03-31"),
            'report_type' => $type,
            'period_from' => '2026-04-01',
            'period_to' => '2027-03-31',
            'alt_mst_id' => 1,
            'alt_vch_id' => 2,
            'payload_json' => $encoded,
            'is_balanced' => true,
            'checksum_sha256' => hash('sha256', $encoded),
            'fetched_at' => now(),
        ]);
    }

    $pdfService = app(PdfRendererService::class);

    $period = ['from' => '2026-04-01', 'to' => '2027-03-31', 'fy_label' => 'FY 2026-27'];

    foreach (array_keys($snapshots) as $type) {
        $html = $pdfService->renderFinancialReportHtml($company, $type, $period, [
            'mode' => 'snapshot',
            'snapshot' => [
                'payload' => $snapshots[$type],
                'fetched_at' => now()->toIso8601String(),
                'is_balanced' => true,
            ],
        ]);

        expect($html)->not->toContain('<pre')
            ->and($html)->toContain('<table');
    }

    foreach (['profit_and_loss', 'balance_sheet', 'trial_balance', 'day_book', 'cash_bank', 'gst_summary', 'reorder_status', 'cost_centre_summary'] as $exportType) {
        $pdfResp = $this->get(route('admin.tally_sync.reports.export', [
            'reportType' => $exportType,
            'format' => 'pdf',
            'from' => '2026-04-01',
            'to' => '2027-03-31',
        ]));

        $pdfResp->assertOk();
        expect(str_starts_with((string) $pdfResp->getContent(), '%PDF-'))->toBeTrue();
    }

    TallyGodown::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'gd-main',
        'name' => 'Main Showroom',
        'sync_to_bagisto' => true,
    ]);

    TallyGodown::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'gd-wh',
        'name' => 'Industrial Warehouse',
        'sync_to_bagisto' => false,
    ]);

    TallyStockItem::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'si-gd-1',
        'name' => 'Brass Handle 10in',
        'stock_group_name' => 'Handles',
        'closing_qty' => '30.0000',
        'closing_rate' => '500.0000',
        'closing_value' => '15000.00',
        'godown_balances_json' => ['Main Showroom' => 10, 'Industrial Warehouse' => 20],
    ]);

    TallyStockItem::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'si-gd-2',
        'name' => 'Concealed Hinge',
        'stock_group_name' => 'Hinges',
        'closing_qty' => '5.0000',
        'closing_rate' => '200.0000',
        'closing_value' => '1000.00',
        'godown_balances_json' => [
            ['godown_guid' => 'gd-main', 'godown_name' => 'Main Showroom', 'closing_qty' => 5, 'closing_value' => '1000.00'],
        ],
    ]);

    $stockJson = $this->getJson(route('admin.tally_sync.stock.index', [
        'company_id' => $company->id,
        'tab' => 'godowns',
    ]))->assertOk();

    $godownsByName = collect($stockJson->json('godowns'))->keyBy('name');

    expect($godownsByName['Main Showroom']['item_count'])->toBe(2)
        ->and((float) $godownsByName['Main Showroom']['total_qty'])->toBe(15.0)
        ->and($godownsByName['Main Showroom']['total_value'])->toBe('6000.00')
        ->and($godownsByName['Industrial Warehouse']['item_count'])->toBe(1)
        ->and((float) $godownsByName['Industrial Warehouse']['total_qty'])->toBe(20.0)
        ->and($godownsByName['Industrial Warehouse']['total_value'])->toBe('10000.00');

    $party = TallyLedger::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'led-stmt-001',
        'name' => 'Jaipur Infra Solutions',
        'parent_group' => 'Sundry Debtors',
        'primary_group' => 'sundry_debtors',
        'opening_balance' => '-1000.00',
        'closing_balance' => '-2500.00',
    ]);

    $saleVch = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'vch-stmt-1',
        'voucher_type' => 'Sales',
        'voucher_type_parent' => 'sales',
        'voucher_number' => 'INV-STMT-1',
        'voucher_date' => '2026-05-05',
        'party_ledger_guid' => 'led-stmt-001',
        'party_name' => 'Jaipur Infra Solutions',
        'total_amount' => '5000.00',
    ]);

    TallyVoucherLedgerEntry::create([
        'tally_company_id' => $company->id,
        'tally_voucher_id' => $saleVch->id,
        'entry_index' => 0,
        'ledger_guid' => 'led-stmt-001',
        'ledger_name' => 'Jaipur Infra Solutions',
        'is_party_ledger' => true,
        'is_debit' => true,
        'signed_amount' => '-5000.00',
    ]);

    $rcptVch = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'vch-stmt-2',
        'voucher_type' => 'Receipt',
        'voucher_type_parent' => 'receipt',
        'voucher_number' => 'RCPT-STMT-1',
        'voucher_date' => '2026-05-12',
        'party_ledger_guid' => 'led-stmt-001',
        'party_name' => 'Jaipur Infra Solutions',
        'total_amount' => '3500.00',
    ]);

    TallyVoucherLedgerEntry::create([
        'tally_company_id' => $company->id,
        'tally_voucher_id' => $rcptVch->id,
        'entry_index' => 0,
        'ledger_guid' => 'led-stmt-001',
        'ledger_name' => 'Jaipur Infra Solutions',
        'is_party_ledger' => true,
        'is_debit' => false,
        'signed_amount' => '3500.00',
    ]);

    $stmtJson = $this->getJson(route('admin.tally_sync.parties.statement', [
        'ledgerId' => $party->id,
        'from' => '2026-04-01',
        'to' => '2027-03-31',
    ]))->assertOk();

    $stmtJson
        ->assertJsonPath('statement.opening_balance_display', '₹1,000.00 Dr')
        ->assertJsonPath('statement.entries.0.running_balance', '₹6,000.00 Dr')
        ->assertJsonPath('statement.entries.1.running_balance', '₹2,500.00 Dr')
        ->assertJsonPath('statement.closing_balance_display', '₹2,500.00 Dr');

    $stmtHtml = $this->get(route('admin.tally_sync.parties.statement', [
        'ledgerId' => $party->id,
        'from' => '2026-04-01',
        'to' => '2027-03-31',
        'format' => 'html',
    ]))->assertOk();

    $stmtHtml->assertSee('Running Balance')
        ->assertSee('6,000.00 Dr')
        ->assertSee('2,500.00 Dr');

    $stmtPdf = $this->get(route('admin.tally_sync.parties.statement', [
        'ledgerId' => $party->id,
        'from' => '2026-04-01',
        'to' => '2027-03-31',
    ]))->assertOk();

    expect(str_starts_with((string) $stmtPdf->getContent(), '%PDF-'))->toBeTrue();
});

// ============================================================================
// 14-Voucher Payloads, Alter Action, Hard-Blocked Delete, And Quotations CRUD
// ============================================================================

it('supports dual-wire party ledgers, stock journals, item invoices, bill/bank allocations, CN/DN fields, alter, and multi-item quotation pdf/share', function () {
    Mail::fake();

    $superAdmin = $this->loginAsAdmin();

    $validRjGstin = '08AABCU9603R1Z'.GstValidator::computeChecksum('08AABCU9603R1Z');

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'gstin' => $validRjGstin,
        'state_name' => 'Rajasthan',
    ]);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);
    $company->update(['settings_json' => ['upi_vpa' => 'shop@icici']]);

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $company->id,
    ])->assertOk();

    $ledgerResp = $this->postJson(route('admin.tally_sync.vouchers.store'), [
        'company_id' => $company->id,
        'entity_type' => 'ledger',
        'master_name' => 'Apex Elite Studio',
        'parent_group' => 'Sundry Debtors',
        'party_gstin' => $validRjGstin,
        'address_text' => "Plot 12, MI Road\nJaipur 302001",
        'mobile' => '9829012345',
        'credit_days' => 30,
    ])->assertStatus(201);

    $ledgerPayload = $ledgerResp->json('payload');

    expect($ledgerPayload['gstin'])->toBe($validRjGstin)
        ->and($ledgerPayload['party_gstin'])->toBe($validRjGstin)
        ->and($ledgerPayload['address_lines'])->toBe(['Plot 12, MI Road', 'Jaipur 302001'])
        ->and($ledgerPayload['address_text'])->toBe("Plot 12, MI Road\nJaipur 302001")
        ->and($ledgerPayload['bill_credit_period'])->toBe('30 Days');

    $alterResp = $this->postJson(route('admin.tally_sync.vouchers.store'), [
        'company_id' => $company->id,
        'entity_type' => 'ledger',
        'tally_action' => 'alter',
        'master_name' => 'Apex Elite Studio',
        'parent_group' => 'Sundry Debtors',
        'gstin' => $validRjGstin,
        'address_lines' => ['Showroom 45, Tonk Road', 'Jaipur'],
    ])->assertStatus(201);

    expect($alterResp->json('payload.tally_action'))->toBe('Alter')
        ->and($alterResp->json('payload.action'))->toBe('Alter')
        ->and($alterResp->json('payload.address_lines'))->toBe(['Showroom 45, Tonk Road', 'Jaipur']);

    $this->postJson(route('admin.tally_sync.vouchers.store'), [
        'company_id' => $company->id,
        'entity_type' => 'ledger',
        'tally_action' => 'delete',
        'master_name' => 'Apex Elite Studio',
    ])->assertStatus(422)
        ->assertJsonPath('error', 'delete_action_forbidden');

    $this->postJson(route('admin.tally_sync.vouchers.store'), [
        'company_id' => $company->id,
        'entity_type' => 'stock_journal',
        'voucher_date' => '2026-06-15',
        'lines' => [
            ['stock_item_name' => 'SS Mortise Lock', 'godown_name' => 'Main Showroom', 'direction' => 'out', 'qty' => 5, 'rate' => 500],
        ],
    ])->assertStatus(422)
        ->assertJsonPath('error', 'stock_journal_lines_required');

    $sjResp = $this->postJson(route('admin.tally_sync.vouchers.store'), [
        'company_id' => $company->id,
        'entity_type' => 'stock_journal',
        'voucher_date' => '2026-06-15',
        'lines' => [
            ['stock_item_guid' => 'si-1', 'stock_item_name' => 'SS Mortise Lock', 'godown_name' => 'Main Showroom', 'direction' => 'out', 'qty' => 5, 'rate' => 500],
            ['stock_item_guid' => 'si-1', 'stock_item_name' => 'SS Mortise Lock', 'godown_name' => 'Industrial Warehouse', 'direction' => 'in', 'qty' => 5, 'rate' => 500],
        ],
    ])->assertStatus(201);

    expect($sjResp->json('payload.lines.0.direction'))->toBe('out')
        ->and($sjResp->json('payload.lines.0.amount_paise'))->toBe(250000)
        ->and($sjResp->json('payload.lines.1.direction'))->toBe('in')
        ->and($sjResp->json('payload.lines.1.amount_paise'))->toBe(-250000);

    $itemInvoiceResp = $this->postJson(route('admin.tally_sync.vouchers.store'), [
        'company_id' => $company->id,
        'entity_type' => 'sales',
        'voucher_date' => '2026-06-16',
        'party_name' => 'Apex Elite Studio',
        'party_gstin' => $validRjGstin,
        'place_of_supply' => 'Rajasthan',
        'lines' => [
            [
                'stock_item_guid' => 'si-1',
                'stock_item_name' => 'SS Mortise Lock',
                'godown_name' => 'Main Showroom',
                'qty' => 10,
                'rate' => 1000,
                'discount_pct' => 10,
                'hsn_code' => '8301',
                'gst_rate' => 18,
            ],
        ],
    ])->assertStatus(201);

    expect($itemInvoiceResp->json('payload.lines.0.taxable_paise'))->toBe(900000)
        ->and($itemInvoiceResp->json('payload.gst_mode'))->toBe('intra_state')
        ->and($itemInvoiceResp->json('payload.ledger_entries.0.signed_amount_paise'))->toBe(-1062000);

    $receiptResp = $this->postJson(route('admin.tally_sync.vouchers.store'), [
        'company_id' => $company->id,
        'entity_type' => 'receipt',
        'voucher_date' => '2026-06-18',
        'party_name' => 'Apex Elite Studio',
        'ledger_entries' => [
            ['ledger_name' => 'HDFC Current A/c', 'is_debit' => true, 'signed_amount_paise' => -500000],
            ['ledger_name' => 'Apex Elite Studio', 'is_party_ledger' => true, 'is_debit' => false, 'signed_amount_paise' => 500000],
        ],
        'bill_allocations' => [
            ['name' => 'INV-2026-01', 'bill_type' => 'Agst Ref', 'amount_paise' => 500000],
        ],
        'bank_allocations' => [
            ['payment_mode' => 'UPI', 'bank_ledger_name' => 'HDFC Current A/c', 'utr_no' => 'UTR409182736', 'date' => '2026-06-18', 'amount_paise' => 500000],
        ],
    ])->assertStatus(201);

    expect($receiptResp->json('payload.ledger_entries.1.bill_allocations.0.bill_type'))->toBe('Agst Ref')
        ->and($receiptResp->json('payload.ledger_entries.1.bill_allocations.0.amount_paise'))->toBe(500000)
        ->and($receiptResp->json('payload.ledger_entries.0.bank_allocations.0.transaction_type'))->toBe('e-Fund Transfer')
        ->and($receiptResp->json('payload.ledger_entries.0.bank_allocations.0.instrument_number'))->toBe('UTR409182736');

    $cnResp = $this->postJson(route('admin.tally_sync.vouchers.store'), [
        'company_id' => $company->id,
        'entity_type' => 'credit_note',
        'voucher_date' => '2026-06-19',
        'party_name' => 'Apex Elite Studio',
        'original_invoice_no' => 'INV-2026-01',
        'original_invoice_date' => '2026-06-16',
        'gst_reason' => '01-Sales Return',
        'ledger_entries' => [
            ['ledger_name' => 'Sales Return', 'is_debit' => true, 'signed_amount_paise' => -100000],
            ['ledger_name' => 'Apex Elite Studio', 'is_party_ledger' => true, 'is_debit' => false, 'signed_amount_paise' => 100000],
        ],
    ])->assertStatus(201);

    expect($cnResp->json('payload.original_invoice_no'))->toBe('INV-2026-01')
        ->and($cnResp->json('payload.orig_vch_no'))->toBe('INV-2026-01')
        ->and($cnResp->json('payload.orig_vch_date'))->toBe('2026-06-16')
        ->and($cnResp->json('payload.gst_reason_for_note'))->toBe('01-Sales Return');

    $quoteCreate = $this->postJson(route('admin.tally_sync.quotations.store'), [
        'company_id' => $company->id,
        'party_name' => 'Apex Elite Studio',
        'party_mobile' => '9829012345',
        'quote_date' => '2026-06-20',
        'valid_until' => '2026-07-05',
        'terms_text' => '50% advance with order.',
        'items' => [
            ['stock_item_name' => 'SS Mortise Lock', 'hsn_code' => '8301', 'unit' => 'NOS', 'qty' => 4, 'rate' => 1000, 'discount_pct' => 5, 'gst_rate' => 18],
            ['stock_item_name' => 'Brass Hinge 4in', 'hsn_code' => '8302', 'unit' => 'PAIR', 'qty' => 10, 'rate' => 200, 'gst_rate' => 18],
        ],
    ])->assertStatus(201);

    $quoteId = (int) $quoteCreate->json('quotation.id');

    expect($quoteCreate->json('quotation.taxable_amount'))->toBe('5800.00')
        ->and($quoteCreate->json('quotation.items_json'))->toHaveCount(2);

    $this->getJson(route('admin.tally_sync.quotations.view', $quoteId))
        ->assertOk()
        ->assertJsonPath('quotation.id', $quoteId);

    $quoteUpdate = $this->putJson(route('admin.tally_sync.quotations.update', $quoteId), [
        'company_id' => $company->id,
        'party_name' => 'Apex Elite Studio',
        'quote_date' => '2026-06-20',
        'items' => [
            ['stock_item_name' => 'SS Mortise Lock', 'hsn_code' => '8301', 'unit' => 'NOS', 'qty' => 2, 'rate' => 1000, 'gst_rate' => 18],
            ['stock_item_name' => 'Brass Hinge 4in', 'hsn_code' => '8302', 'unit' => 'PAIR', 'qty' => 5, 'rate' => 200, 'gst_rate' => 18],
            ['stock_item_name' => 'Door Closer 80kg', 'hsn_code' => '8302', 'unit' => 'NOS', 'qty' => 1, 'rate' => 1500, 'gst_rate' => 18],
        ],
    ])->assertOk();

    expect($quoteUpdate->json('quotation.taxable_amount'))->toBe('4500.00')
        ->and($quoteUpdate->json('quotation.items_json'))->toHaveCount(3);

    $quotePdf = $this->get(route('admin.tally_sync.quotations.pdf', $quoteId))->assertOk();
    expect(str_starts_with((string) $quotePdf->getContent(), '%PDF-'))->toBeTrue();

    $quoteShare = $this->postJson(route('admin.tally_sync.quotations.share', $quoteId), [
        'channel' => 'whatsapp_wa_me',
        'recipient' => '9829012345',
    ])->assertOk();

    expect($quoteShare->json('wa_me_url'))->toStartWith('https://wa.me/919829012345?text=')
        ->and($quoteShare->json('public_pdf_url'))->toContain('/api/tally-sync/v1/public-pdf/quotation/'.$quoteId);

    $this->postJson(route('admin.tally_sync.quotations.share', $quoteId), [
        'channel' => 'email',
        'recipient' => 'buyer@studio.example',
    ])->assertOk()
        ->assertJsonPath('status', 'sent');

    Mail::assertSent(TallyNotificationMail::class, static fn (TallyNotificationMail $mail): bool => $mail->hasTo('buyer@studio.example'));

    $this->postJson(route('admin.tally_sync.quotations.cancel', $quoteId))
        ->assertOk()
        ->assertJsonPath('quotation.status', 'cancelled');
});

// ============================================================================
// Real Mail Delivery, Signed Public PDF Route, Reminders, And Scheduled Backups
// ============================================================================

it('sends real emails with honest failure logging, serves signed public PDFs without login, toggles reminders, and schedules automated backups', function () {
    Storage::fake('private');
    Mail::fake();
    config()->set('tally-sync.backup_disk', 'private');

    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);
    $company->update([
        'settings_json' => [
            'upi_vpa' => 'shop@okhdfcbank',
            'digest_email' => 'owner@shop.example',
            'monthly_report_email' => 'ca-owner@shop.example',
        ],
    ]);

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $company->id,
    ])->assertOk();

    $uuid = '11111111-2222-3333-4444-555555555555';
    Storage::disk('private')->put("tally-backups/{$uuid}.otbak", 'ciphertext');

    $snapshot = TallyBackupSnapshot::create([
        'tally_company_id' => $company->id,
        'backup_uuid' => $uuid,
        'status' => 'verified',
        'snapshot_method' => 'vss',
        'retention_tier' => 'daily',
        'storage_disk' => 'private',
        'storage_path' => "tally-backups/{$uuid}.otbak",
        'upload_mode' => 'relay',
        'chunk_size_bytes' => 8388608,
        'total_chunks' => 1,
        'encrypted_bytes' => 10,
        'company_folder_number' => '100001',
        'key_fingerprint' => 'abcdef1234567890',
        'ciphertext_sha256' => hash('sha256', 'ciphertext'),
        'verified_at' => now(),
    ]);

    $backupService = app(BackupService::class);

    $caOk = $backupService->createCaShareLink($snapshot, 'auditor@firm.example', 12, (int) $superAdmin->id);
    expect($caOk['status'])->toBe('sent')
        ->and($caOk['email_sent'])->toBeTrue();

    Mail::assertSent(TallyNotificationMail::class, static fn (TallyNotificationMail $mail): bool => $mail->hasTo('auditor@firm.example'));

    $caBad = $backupService->createCaShareLink($snapshot, 'not-an-email', 12, (int) $superAdmin->id);
    expect($caBad['status'])->toBe('failed')
        ->and($caBad['email_sent'])->toBeFalse();

    $digestService = app(DigestService::class);

    $daily = $digestService->sendDailyOwnerDigest($company, '2026-06-25', 'hi_Latn');
    expect($daily['status'])->toBe('sent')
        ->and($daily['email_sent'])->toBeTrue();

    Mail::assertSent(TallyNotificationMail::class, static fn (TallyNotificationMail $mail): bool => $mail->hasTo('owner@shop.example'));

    $monthly = $digestService->generateMonthlyBusinessReport($company, 2026, 5, 'en');
    expect($monthly['status'])->toBe('sent')
        ->and($monthly['email_sent'])->toBeTrue();

    Mail::assertSent(TallyNotificationMail::class, static fn (TallyNotificationMail $mail): bool => $mail->hasTo('ca-owner@shop.example') && $mail->attachmentBytes !== null);

    $voucher = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'vch-pub-pdf-1',
        'voucher_type' => 'Sales',
        'voucher_type_parent' => 'sales',
        'voucher_number' => 'PUB-001',
        'voucher_date' => '2026-06-25',
        'party_name' => 'Public Customer',
        'total_amount' => '2360.00',
        'taxable_amount' => '2000.00',
        'tax_amount' => '360.00',
    ]);

    $ledger = TallyLedger::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'led-pub-pdf-1',
        'name' => 'Public Customer',
        'parent_group' => 'Sundry Debtors',
        'primary_group' => 'sundry_debtors',
        'mobile' => '9829099887',
        'closing_balance' => '-2360.00',
    ]);

    $quotation = TallyQuotation::create([
        'tally_company_id' => $company->id,
        'quote_number' => 'QT-PUB-001',
        'quote_date' => '2026-06-25',
        'party_name' => 'Public Customer',
        'status' => 'draft',
        'taxable_amount' => '1000.00',
        'tax_amount' => '180.00',
        'total_amount' => '1180.00',
        'items_json' => [
            ['stock_item_name' => 'Latch', 'qty' => 2, 'rate_paise' => 50000, 'gst_rate' => 18, 'taxable_paise' => 100000, 'tax_paise' => 18000, 'line_total_paise' => 118000],
        ],
    ]);

    $shareRedirect = $this->post(route('admin.tally_sync.vouchers.share', $voucher->id), [
        'channel' => 'whatsapp_wa_me',
        'recipient' => '9829099887',
    ])->assertRedirect();

    $shareRedirect->assertSessionHas('tally_wa_me_url');
    $flashedWaUrl = (string) session('tally_wa_me_url');
    expect($flashedWaUrl)->toContain('wa.me/919829099887')
        ->and(rawurldecode($flashedWaUrl))->toContain('/api/tally-sync/v1/public-pdf/voucher/'.$voucher->id);

    $remRedirect = $this->post(route('admin.tally_sync.reminders.send'), [
        'company_id' => $company->id,
        'ledger_guid' => 'led-pub-pdf-1',
        'channel' => 'whatsapp_wa_me',
        'locale' => 'hi_Latn',
    ])->assertRedirect();

    $remRedirect->assertSessionHas('tally_wa_me_url')
        ->assertSessionHas('tally_reminder_results');
    expect(rawurldecode((string) session('tally_wa_me_url')))->toContain('/api/tally-sync/v1/public-pdf/statement/'.$ledger->id);

    $dailyRuleResp = $this->postJson(route('admin.tally_sync.reminders.rules.store'), [
        'company_id' => $company->id,
        'name' => 'Daily Overdue Nudge',
        'scope_type' => 'all_debtors',
        'channel' => 'email',
        'cadence' => 'daily',
        'offset_days' => 1,
        'send_time_ist' => '09:30',
        'is_enabled' => true,
    ])->assertStatus(201);

    $ruleId = (int) $dailyRuleResp->json('rule.id');

    $this->patchJson(route('admin.tally_sync.reminders.rules.toggle', $ruleId), [
        'company_id' => $company->id,
    ])->assertOk()
        ->assertJsonPath('is_enabled', false);

    $this->postJson(route('admin.tally_sync.reminders.rules.toggle', $ruleId), [
        'company_id' => $company->id,
    ])->assertOk()
        ->assertJsonPath('is_enabled', true);

    $pdfService = app(PdfRendererService::class);
    $signedVoucherUrl = $pdfService->signedPublicPdfUrl('voucher', (int) $voucher->id, (int) $company->id);
    $signedStatementUrl = $pdfService->signedPublicPdfUrl('statement', (int) $ledger->id, (int) $company->id);
    $signedQuoteUrl = $pdfService->signedPublicPdfUrl('quotation', (int) $quotation->id, (int) $company->id);
    $expiredUrl = URL::temporarySignedRoute('tally_sync.api.public_pdf', now()->subMinute(), [
        'type' => 'voucher',
        'id' => $voucher->id,
        'company_id' => $company->id,
    ]);

    auth()->guard('admin')->logout();

    $pubVch = $this->get($signedVoucherUrl)->assertOk();
    expect(str_starts_with((string) $pubVch->getContent(), '%PDF-'))->toBeTrue();

    $pubStmt = $this->get($signedStatementUrl)->assertOk();
    expect(str_starts_with((string) $pubStmt->getContent(), '%PDF-'))->toBeTrue();

    $pubQuote = $this->get($signedQuoteUrl)->assertOk();
    expect(str_starts_with((string) $pubQuote->getContent(), '%PDF-'))->toBeTrue();

    $this->get('/api/tally-sync/v1/public-pdf/voucher/'.$voucher->id)->assertStatus(403);
    $this->get($signedVoucherUrl.'&tampered=1')->assertStatus(403);
    $this->get($expiredUrl)->assertStatus(403);

    $company->update([
        'backup_requested_at' => null,
        'backup_policy_json' => [
            'enabled' => true,
            'cadence' => 'daily',
            'time_ist' => '02:00',
        ],
    ]);

    TallyBackupSnapshot::where('tally_company_id', $company->id)->update([
        'verified_at' => Carbon::create(2026, 7, 9, 3, 0, 0, 'Asia/Kolkata'),
    ]);

    expect(Artisan::call('tally-sync:schedule-backups', [
        '--company' => (string) $company->id,
        '--now' => '2026-07-10 01:30',
    ]))->toBe(0);
    expect($company->fresh()->backup_requested_at)->toBeNull();

    expect(Artisan::call('tally-sync:schedule-backups', [
        '--company' => (string) $company->id,
        '--now' => '2026-07-10 02:15',
    ]))->toBe(0);
    expect($company->fresh()->backup_requested_at)->not->toBeNull();

    $company->refresh();
    $company->update([
        'backup_requested_at' => null,
        'backup_policy_json' => ['enabled' => true, 'cadence' => 'weekly', 'time_ist' => '02:00'],
    ]);

    expect(Artisan::call('tally-sync:schedule-backups', [
        '--company' => (string) $company->id,
        '--now' => '2026-07-12 03:00',
    ]))->toBe(0);
    expect($company->fresh()->backup_requested_at)->toBeNull();

    expect(Artisan::call('tally-sync:schedule-backups', [
        '--company' => (string) $company->id,
        '--now' => '2026-07-17 03:00',
    ]))->toBe(0);
    expect($company->fresh()->backup_requested_at)->not->toBeNull();

    $company->refresh();
    $company->update([
        'backup_requested_at' => null,
        'backup_policy_json' => ['enabled' => true, 'cadence' => 'monthly', 'time_ist' => '02:00'],
    ]);

    expect(Artisan::call('tally-sync:schedule-backups', [
        '--company' => (string) $company->id,
        '--now' => '2026-07-20 03:00',
    ]))->toBe(0);
    expect($company->fresh()->backup_requested_at)->toBeNull();

    expect(Artisan::call('tally-sync:schedule-backups', [
        '--company' => (string) $company->id,
        '--now' => '2026-08-01 03:00',
    ]))->toBe(0);
    expect($company->fresh()->backup_requested_at)->not->toBeNull();

    $scheduledCommands = collect(app(Schedule::class)->events())
        ->map(static fn ($event): string => (string) $event->command);

    expect($scheduledCommands->contains(static fn (string $cmd): bool => str_contains($cmd, 'tally-sync:schedule-backups')))->toBeTrue();

    Mail::shouldReceive('to')->andThrow(new RuntimeException('SMTP connection refused'));

    $failedShare = $backupService->createCaShareLink($snapshot, 'auditor@firm.example', 12, (int) $superAdmin->id);
    expect($failedShare['status'])->toBe('failed')
        ->and($failedShare['email_sent'])->toBeFalse()
        ->and(TallyCommunicationLog::find($failedShare['log_id'])?->status)->toBe('failed');

    $failedDaily = $digestService->sendDailyOwnerDigest($company, '2026-06-26', 'hi_Latn', 'owner@shop.example');
    expect($failedDaily['status'])->toBe('failed')
        ->and($failedDaily['email_sent'])->toBeFalse();

    $failedMonthly = $digestService->generateMonthlyBusinessReport($company, 2026, 4, 'en', 'ca-owner@shop.example');
    expect($failedMonthly['status'])->toBe('failed')
        ->and($failedMonthly['email_sent'])->toBeFalse();
});

// ============================================================================
// Granular RBAC Enforcement Across Stock, Ledgers, Receivables, And Vouchers
// ============================================================================

it('enforces can_view_purchase_cost, allowed_ledger_groups_json, allowed_stock_groups_json, and voucher permissions', function () {
    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $hingeItem = TallyStockItem::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'stk-rbac-hinge',
        'name' => 'Soft Close Hinge',
        'stock_group_name' => 'Hinges',
        'closing_qty' => '20.0000',
        'closing_rate' => '150.0000',
        'closing_value' => '3000.00',
        'standard_cost' => '120.0000',
    ]);

    $lockItem = TallyStockItem::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'stk-rbac-lock',
        'name' => 'Mortise Lock',
        'stock_group_name' => 'Locks',
        'closing_qty' => '10.0000',
        'closing_rate' => '800.0000',
        'closing_value' => '8000.00',
        'standard_cost' => '650.0000',
    ]);

    $northLedger = TallyLedger::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'led-rbac-north',
        'name' => 'North Zone Hardware',
        'parent_group' => 'North Debtors',
        'primary_group' => 'sundry_debtors',
        'mobile' => '9829011111',
        'closing_balance' => '-5000.00',
    ]);

    $southLedger = TallyLedger::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'led-rbac-south',
        'name' => 'South Zone Hardware',
        'parent_group' => 'South Debtors',
        'primary_group' => 'sundry_debtors',
        'mobile' => '9829022222',
        'closing_balance' => '-9000.00',
    ]);

    TallyOutstandingBill::create([
        'tally_company_id' => $company->id,
        'bill_key_hash' => hash('sha256', 'rbac-north-bill'),
        'ledger_guid' => 'led-rbac-north',
        'party_name' => 'North Zone Hardware',
        'party_group' => 'North Debtors',
        'bill_name' => 'INV-N-1',
        'bill_date' => '2026-04-01',
        'due_date' => '2026-05-01',
        'bill_type' => 'receivable',
        'opening_amount' => '-5000.00',
        'pending_amount' => '-5000.00',
        'is_debit' => true,
        'snapshot_batch_id' => 'rbac-snap',
    ]);

    TallyOutstandingBill::create([
        'tally_company_id' => $company->id,
        'bill_key_hash' => hash('sha256', 'rbac-south-bill'),
        'ledger_guid' => 'led-rbac-south',
        'party_name' => 'South Zone Hardware',
        'party_group' => 'South Debtors',
        'bill_name' => 'INV-S-1',
        'bill_date' => '2026-04-01',
        'due_date' => '2026-05-01',
        'bill_type' => 'receivable',
        'opening_amount' => '-9000.00',
        'pending_amount' => '-9000.00',
        'is_debit' => true,
        'snapshot_batch_id' => 'rbac-snap',
    ]);

    $salesVoucher = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'vch-rbac-sale',
        'remote_id' => 'ot-rbac-sale',
        'voucher_type' => 'Sales',
        'voucher_type_parent' => 'sales',
        'voucher_number' => 'S-RBAC-1',
        'voucher_date' => '2026-06-15',
        'party_name' => 'North Zone Hardware',
        'total_amount' => '5000.00',
    ]);

    $purchaseVoucher = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'vch-rbac-pur',
        'voucher_type' => 'Purchase',
        'voucher_type_parent' => 'purchase',
        'voucher_number' => 'P-RBAC-1',
        'voucher_date' => '2026-06-15',
        'party_name' => 'Steel Mill Vendor',
        'total_amount' => '12000.00',
    ]);

    $receiptVoucher = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'vch-rbac-rcpt',
        'voucher_type' => 'Receipt',
        'voucher_type_parent' => 'receipt',
        'voucher_number' => 'R-RBAC-1',
        'voucher_date' => '2026-06-16',
        'party_name' => 'North Zone Hardware',
        'total_amount' => '2000.00',
    ]);

    $staffRole = Role::factory()->create([
        'permission_type' => 'custom',
        'permissions' => [
            'tally_sync',
            'tally_sync.dashboard',
            'tally_sync.stock',
            'tally_sync.parties',
            'tally_sync.reminders',
            'tally_sync.vouchers',
            'tally_sync.vouchers.create',
            'tally_sync.vouchers.cancel',
        ],
    ]);

    $scopedStaff = Admin::factory()->create(['role_id' => $staffRole->id, 'status' => 1]);

    TallyCompanyUserAccess::create([
        'tally_company_id' => $company->id,
        'admin_id' => $scopedStaff->id,
        'role_preset' => 'custom',
        'can_view_purchase_cost' => false,
        'allowed_ledger_groups_json' => ['North Debtors'],
        'allowed_stock_groups_json' => ['Hinges'],
        'voucher_permissions_json' => [
            'sales' => ['read' => true, 'create' => true, 'cancel' => false],
            'receipt' => ['read' => true, 'create' => false, 'cancel' => false],
            'purchase' => ['read' => true, 'create' => false, 'cancel' => false],
        ],
    ]);

    $stockGrid = $this->actingAs($scopedStaff, 'admin')
        ->getJson(
            route('admin.tally_sync.stock.index', ['company_id' => $company->id]),
            ['X-Requested-With' => 'XMLHttpRequest']
        )->assertOk();

    expect($stockGrid->json('meta.total'))->toBe(1)
        ->and($stockGrid->json('records.0.name'))->toBe('Soft Close Hinge')
        ->and($stockGrid->json('records.0.closing_value'))->toContain('Restricted');

    $this->actingAs($scopedStaff, 'admin')
        ->getJson(route('admin.tally_sync.stock.movement', ['itemId' => $hingeItem->id, 'company_id' => $company->id]))
        ->assertOk()
        ->assertJsonPath('item.standard_cost', null)
        ->assertJsonPath('item.closing_rate', null)
        ->assertJsonPath('item.closing_value', null);

    $this->actingAs($scopedStaff, 'admin')
        ->getJson(route('admin.tally_sync.stock.movement', ['itemId' => $lockItem->id, 'company_id' => $company->id]))
        ->assertStatus(403);

    $ledgerGrid = $this->actingAs($scopedStaff, 'admin')
        ->getJson(
            route('admin.tally_sync.parties.index', ['company_id' => $company->id]),
            ['X-Requested-With' => 'XMLHttpRequest']
        )->assertOk();

    expect($ledgerGrid->json('meta.total'))->toBe(1)
        ->and($ledgerGrid->json('records.0.name'))->toContain('North Zone Hardware');

    $this->actingAs($scopedStaff, 'admin')
        ->getJson(route('admin.tally_sync.parties.view', ['ledgerId' => $northLedger->id, 'company_id' => $company->id]))
        ->assertOk();

    $this->actingAs($scopedStaff, 'admin')
        ->getJson(route('admin.tally_sync.parties.view', ['ledgerId' => $southLedger->id, 'company_id' => $company->id]))
        ->assertStatus(403);

    $recGrid = $this->actingAs($scopedStaff, 'admin')
        ->getJson(
            route('admin.tally_sync.receivables.index', ['company_id' => $company->id, 'bill_type' => 'receivable']),
            ['X-Requested-With' => 'XMLHttpRequest']
        )->assertOk();

    expect($recGrid->json('meta.total'))->toBe(1)
        ->and($recGrid->json('records.0.bill_name'))->toBe('INV-N-1');

    $this->actingAs($scopedStaff, 'admin')
        ->postJson(route('admin.tally_sync.reminders.send'), [
            'company_id' => $company->id,
            'ledger_guid' => 'led-rbac-south',
            'channel' => 'whatsapp_wa_me',
        ])->assertStatus(403);

    $this->actingAs($scopedStaff, 'admin')
        ->getJson(route('admin.tally_sync.vouchers.view', ['id' => $purchaseVoucher->id, 'company_id' => $company->id]))
        ->assertOk()
        ->assertJsonPath('purchase_cost_redacted', true)
        ->assertJsonPath('formatted_total', 'Restricted')
        ->assertJsonPath('voucher.total_amount', null);

    $this->actingAs($scopedStaff, 'admin')
        ->getJson(route('admin.tally_sync.dashboard.stats', ['company_id' => $company->id]))
        ->assertOk()
        ->assertJsonPath('canViewPurchaseCost', false)
        ->assertJsonPath('kpis.purchase.formatted', 'Restricted')
        ->assertJsonPath('kpis.purchase_orders.formatted', 'Restricted');

    $this->actingAs($scopedStaff, 'admin')
        ->postJson(route('admin.tally_sync.vouchers.cancel', ['id' => $salesVoucher->id, 'company_id' => $company->id]), [
            'reason' => 'Not permitted',
        ])->assertStatus(403);

    $this->actingAs($scopedStaff, 'admin')
        ->postJson(route('admin.tally_sync.vouchers.store'), [
            'company_id' => $company->id,
            'entity_type' => 'receipt',
            'voucher_date' => '2026-06-20',
            'ledger_entries' => [
                ['ledger_name' => 'Cash', 'is_debit' => true, 'signed_amount_paise' => -10000],
                ['ledger_name' => 'North Zone Hardware', 'is_debit' => false, 'signed_amount_paise' => 10000],
            ],
        ])->assertStatus(403);

    $this->actingAs($scopedStaff, 'admin')
        ->postJson(route('admin.tally_sync.vouchers.store'), [
            'company_id' => $company->id,
            'entity_type' => 'sales',
            'voucher_date' => '2026-06-20',
            'ledger_entries' => [
                ['ledger_name' => 'North Zone Hardware', 'is_party_ledger' => true, 'is_debit' => true, 'signed_amount_paise' => -10000],
                ['ledger_name' => 'Sales', 'is_debit' => false, 'signed_amount_paise' => 10000],
            ],
        ])->assertStatus(201);

    TallyCompanyUserAccess::where('tally_company_id', $company->id)
        ->where('admin_id', $scopedStaff->id)
        ->update([
            'voucher_permissions_json' => [
                'sales' => ['read' => true, 'create' => true, 'cancel' => false],
            ],
        ]);

    $vchGrid = $this->actingAs($scopedStaff, 'admin')
        ->getJson(
            route('admin.tally_sync.vouchers.index', ['company_id' => $company->id]),
            ['X-Requested-With' => 'XMLHttpRequest']
        )->assertOk();

    expect($vchGrid->json('meta.total'))->toBe(1)
        ->and($vchGrid->json('records.0.voucher_number'))->toContain('S-RBAC-1');

    $this->actingAs($scopedStaff, 'admin')
        ->getJson(route('admin.tally_sync.vouchers.view', ['id' => $receiptVoucher->id, 'company_id' => $company->id]))
        ->assertStatus(403);
});

// ============================================================================
// Blade UI Rendering Parity, WhatsApp Banner, And Mobile Controls Across Views
// ============================================================================

it('renders structured report tables, full voucher composer, multi-item quotations, whatsapp banners, party ageing, and reminder controls with zero pre json dumps', function () {
    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $company->id,
    ])->assertOk();

    $godown = TallyGodown::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'gd-ui-main',
        'name' => 'Jaipur Warehouse',
        'sync_to_bagisto' => true,
    ]);

    TallyStockItem::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'stk-ui-1',
        'name' => 'Brass Tower Bolt 6in',
        'stock_group_name' => 'Bolts',
        'base_unit' => 'NOS',
        'hsn_code' => '8302',
        'gst_rate' => '18.00',
        'closing_qty' => '15.0000',
        'closing_rate' => '200.0000',
        'closing_value' => '3000.00',
        'reorder_level' => '20.0000',
        'min_order_qty' => '50.0000',
        'godown_balances_json' => [
            ['godown_guid' => $godown->tally_guid, 'godown_name' => $godown->name, 'closing_qty' => 15, 'closing_value' => 3000],
        ],
    ]);

    $ledger = TallyLedger::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'led-ui-1',
        'name' => 'Shree Ganesh Hardware',
        'parent_group' => 'Sundry Debtors',
        'primary_group' => 'sundry_debtors',
        'mobile' => '9829012345',
        'opening_balance' => '-1000.00',
        'closing_balance' => '-6900.00',
    ]);

    TallyOutstandingBill::create([
        'tally_company_id' => $company->id,
        'bill_key_hash' => hash('sha256', 'ui-bill-1'),
        'ledger_guid' => $ledger->tally_guid,
        'party_name' => $ledger->name,
        'bill_name' => 'INV-UI-1',
        'bill_date' => '2026-04-10',
        'due_date' => '2026-05-10',
        'bill_type' => 'receivable',
        'opening_amount' => '-5900.00',
        'pending_amount' => '-5900.00',
        'is_debit' => true,
        'snapshot_batch_id' => 'ui-snap',
    ]);

    $voucher = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'vch-ui-1',
        'voucher_type' => 'Sales',
        'voucher_type_parent' => 'sales',
        'voucher_number' => 'INV-UI-1',
        'voucher_date' => '2026-06-10',
        'party_ledger_guid' => $ledger->tally_guid,
        'party_name' => $ledger->name,
        'taxable_amount' => '5000.00',
        'tax_amount' => '900.00',
        'total_amount' => '5900.00',
    ]);

    TallyVoucherLedgerEntry::create([
        'tally_company_id' => $company->id,
        'tally_voucher_id' => $voucher->id,
        'entry_index' => 0,
        'ledger_guid' => $ledger->tally_guid,
        'ledger_name' => $ledger->name,
        'is_party_ledger' => true,
        'is_debit' => true,
        'signed_amount' => '-5900.00',
    ]);

    $batchPayload = json_encode([
        'items' => [
            ['name' => 'Brass Tower Bolt 6in', 'batches' => [['batch_name' => 'B-2026', 'godown_name' => 'Jaipur Warehouse', 'mfg_date' => '2026-01-01', 'expiry_date' => '2028-01-01', 'closing_qty' => 15, 'closing_value' => 3000]]],
        ],
    ], JSON_THROW_ON_ERROR);

    TallyReportSnapshot::create([
        'tally_company_id' => $company->id,
        'report_key_hash' => hash('sha256', 'batch_summary|2026-04-01|2027-03-31'),
        'report_type' => 'batch_summary',
        'period_from' => '2026-04-01',
        'period_to' => '2027-03-31',
        'alt_mst_id' => 1,
        'alt_vch_id' => 1,
        'payload_json' => $batchPayload,
        'checksum_sha256' => hash('sha256', $batchPayload),
        'fetched_at' => now(),
    ]);

    $quotation = TallyQuotation::create([
        'tally_company_id' => $company->id,
        'quote_number' => 'QT-UI-001',
        'quote_date' => '2026-06-10',
        'party_name' => $ledger->name,
        'party_mobile' => '9829012345',
        'status' => 'draft',
        'taxable_amount' => '1000.00',
        'tax_amount' => '180.00',
        'total_amount' => '1180.00',
        'items_json' => [
            ['stock_item_name' => 'Brass Tower Bolt 6in', 'qty' => 5, 'rate_paise' => 20000, 'gst_rate' => 18, 'taxable_paise' => 100000, 'tax_paise' => 18000, 'line_total_paise' => 118000],
        ],
    ]);

    $this->get(route('admin.tally_sync.dashboard.index'))
        ->assertOk()
        ->assertSee('id="tally-dashboard-fy"', false)
        ->assertSee('data-from=', false)
        ->assertSee('tally-dashboard-period-mode', false);

    foreach (['day_book', 'cash_bank', 'monthly_business_report', 'batch_summary', 'gst_summary'] as $slug) {
        $this->get(route('admin.tally_sync.reports.show', $slug))
            ->assertOk()
            ->assertDontSee('<pre', false);
    }

    $this->get(route('admin.tally_sync.stock.index', ['tab' => 'godowns']))
        ->assertOk()
        ->assertSee('Jaipur Warehouse')
        ->assertSee('3,000.00');

    $this->get(route('admin.tally_sync.stock.index', ['tab' => 'batches']))
        ->assertOk()
        ->assertSee('B-2026')
        ->assertDontSee('<pre', false);

    $this->get(route('admin.tally_sync.vouchers.create'))
        ->assertOk()
        ->assertSee('Inventory Item Lines')
        ->assertSee('Bill Allocations (Agst Ref / Advance)')
        ->assertSee('Bank / Cheque / UTR Details');

    $this->withSession(['tally_wa_me_url' => 'https://wa.me/919829012345?text=Invoice'])
        ->get(route('admin.tally_sync.vouchers.view', $voucher->id))
        ->assertOk()
        ->assertSee('Open WhatsApp (wa.me)')
        ->assertSee('https://wa.me/919829012345?text=Invoice', false);

    $this->withSession(['tally_wa_me_url' => 'https://wa.me/919829012345?text=Quote'])
        ->get(route('admin.tally_sync.quotations.index', ['edit' => $quotation->id]))
        ->assertOk()
        ->assertSee('v-opentally-quotation-form', false)
        ->assertSee('Quotation PDF')
        ->assertSee('Open WhatsApp (wa.me)');

    $this->withSession(['tally_wa_me_url' => 'https://wa.me/919829012345?text=Due'])
        ->get(route('admin.tally_sync.parties.view', $ledger->id))
        ->assertOk()
        ->assertSee('Outstanding Ageing Breakdown')
        ->assertSee('Running Balance')
        ->assertSee('Open WhatsApp (wa.me)');

    $this->withSession([
        'tally_reminder_results' => [
            ['party_name' => $ledger->name, 'wa_me_url' => 'https://wa.me/919829012345?text=Bulk1'],
            ['party_name' => 'Second Party', 'wa_me_url' => 'https://wa.me/919829099999?text=Bulk2'],
        ],
    ])
        ->get(route('admin.tally_sync.receivables.index'))
        ->assertOk()
        ->assertSee('https://wa.me/919829012345?text=Bulk1', false)
        ->assertSee('https://wa.me/919829099999?text=Bulk2', false);

    $this->get(route('admin.tally_sync.reminders.index'))
        ->assertOk()
        ->assertSee('Shree Ganesh Hardware')
        ->assertSee('Daily')
        ->assertSee('Send Instant Payment Reminder');

    $this->get(route('admin.tally_sync.backups.index'))
        ->assertOk()
        ->assertSee('Automated Cloud Backup Schedule');

    $this->get(route('admin.tally_sync.approvals.index'))->assertOk();
    $this->get(route('admin.tally_sync.team_access.index'))->assertOk();
    $this->get(route('admin.tally_sync.settings.index'))->assertOk();
    $this->get(route('admin.tally_sync.setup.index'))->assertOk();

    $pdfService = app(PdfRendererService::class);

    $bsNormalized = $pdfService->normalizeReportTables('balance_sheet', [
        'mode' => 'snapshot',
        'snapshot' => [
            'payload' => [
                'liabilities' => [
                    'capital_account_paise' => 78000000,
                    'current_liabilities_paise' => 8843729,
                    'profit_and_loss_paise' => 4705271,
                    'total_liabilities_paise' => 91549000,
                ],
                'assets' => [
                    'fixed_assets_paise' => 920000,
                    'closing_stock_paise' => 28229000,
                    'sundry_debtors_paise' => 19900000,
                    'cash_and_bank_paise' => 42500000,
                    'total_assets_paise' => 91549000,
                ],
                'difference_paise' => 0,
            ],
        ],
    ]);

    expect($bsNormalized['layout'])->toBe('t_account')
        ->and($bsNormalized['left_section']['rows'])->toHaveCount(3)
        ->and($bsNormalized['right_section']['rows'])->toHaveCount(4)
        ->and($bsNormalized['left_section']['total'])->toBe('₹9,15,490.00')
        ->and($bsNormalized['right_section']['total'])->toBe('₹9,15,490.00');

    $pnlNormalized = $pdfService->normalizeReportTables('profit_and_loss', [
        'mode' => 'snapshot',
        'snapshot' => [
            'payload' => [
                'sales_accounts_paise' => 13076271,
                'closing_stock_paise' => 28229000,
                'opening_stock_paise' => 25000000,
                'purchase_accounts_paise' => 8500000,
                'direct_expenses_paise' => 1250000,
                'gross_profit_paise' => 6555271,
                'indirect_expenses_paise' => 1850000,
                'net_profit_paise' => 4705271,
            ],
        ],
    ]);

    expect($pnlNormalized['layout'])->toBe('t_account')
        ->and($pnlNormalized['left_section']['total'])->toBe($pnlNormalized['right_section']['total'])
        ->and($pnlNormalized['left_section']['total'])->toBe('₹4,13,052.71');

    $tbNormalized = $pdfService->normalizeReportTables('trial_balance', [
        'mode' => 'snapshot',
        'snapshot' => [
            'payload' => [
                'total_debit_paise' => 101850000,
                'total_credit_paise' => 101850000,
                'difference_paise' => 0,
                'groups' => [
                    ['name' => 'Current Assets', 'debit_paise' => 62400000, 'credit_paise' => 0],
                    ['name' => 'Capital Account', 'debit_paise' => 0, 'credit_paise' => 101850000],
                ],
            ],
        ],
    ]);

    expect($tbNormalized['sections'][0]['rows'])->toHaveCount(2)
        ->and($tbNormalized['sections'][0]['rows'][0]['cells'][0])->toBe('Current Assets')
        ->and($tbNormalized['sections'][0]['footer'][1])->toBe('₹10,18,500.00');

    $stockNormalized = $pdfService->normalizeReportTables('stock_summary', [
        'mode' => 'snapshot',
        'snapshot' => [
            'payload' => [
                'total_items' => 8,
                'total_closing_value_paise' => 28229000,
                'groups' => [
                    ['name' => 'Architectural Locks', 'qty' => '87.0000', 'value_paise' => 14273000],
                    ['name' => 'Door Handles & Pulls', 'qty' => '182.0000', 'value_paise' => 9336000],
                ],
            ],
        ],
    ]);

    expect($stockNormalized['sections'][0]['rows'])->toHaveCount(2)
        ->and($stockNormalized['sections'][0]['rows'][0]['cells'][0])->toBe('Architectural Locks')
        ->and($stockNormalized['sections'][0]['footer'][2])->toBe('₹2,82,290.00');
});
