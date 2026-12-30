<?php

use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use OpenTally\BagistoTallySync\Models\TallyVoucherLedgerEntry;
use OpenTally\BagistoTallySync\Models\TallyVoucherLine;
use OpenTally\BagistoTallySync\Services\PdfRendererService;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

// ============================================================================
// Book Mode Auto-Detection, Explicit Overrides, And Connector Port Metadata
// ============================================================================

it('auto-detects gst and non_gst book mode from gstin and honors explicit settings_json overrides', function () {
    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $gstRegistered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'name' => 'Apex GST Traders',
        'company_number' => '100010',
        'gstin' => '08AABCU9603R1ZM',
        'source_port' => 9000,
        'source_label' => 'Primary GST Tally',
    ]);

    $nonGstRegistered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'name' => 'Apex Retail Cash Books',
        'company_number' => '100011',
        'gstin' => '',
        'source_port' => 9001,
        'source_label' => 'Secondary Non-GST Tally',
    ]);

    $gstCompany = TallyCompany::findOrFail($gstRegistered['tally_company_id']);
    $nonGstCompany = TallyCompany::findOrFail($nonGstRegistered['tally_company_id']);

    expect($gstCompany->bookMode())->toBe('gst')
        ->and($gstCompany->isNonGstBook())->toBeFalse()
        ->and($gstCompany->sourcePort())->toBe(9000)
        ->and($gstCompany->sourceLabel())->toBe('Primary GST Tally')
        ->and($gstRegistered['book_mode'])->toBe('gst')
        ->and($gstRegistered['source_port'])->toBe(9000)
        ->and($gstRegistered['source_label'])->toBe('Primary GST Tally');

    expect($nonGstCompany->bookMode())->toBe('non_gst')
        ->and($nonGstCompany->isNonGstBook())->toBeTrue()
        ->and($nonGstCompany->sourcePort())->toBe(9001)
        ->and($nonGstCompany->sourceLabel())->toBe('Secondary Non-GST Tally')
        ->and($nonGstRegistered['book_mode'])->toBe('non_gst')
        ->and($nonGstRegistered['source_port'])->toBe(9001)
        ->and($nonGstRegistered['source_label'])->toBe('Secondary Non-GST Tally');

    $gstCompany->update([
        'settings_json' => array_merge($gstCompany->settings_json ?? [], ['book_mode' => 'non_gst']),
    ]);

    expect($gstCompany->fresh()->bookMode())->toBe('non_gst')
        ->and($gstCompany->fresh()->isNonGstBook())->toBeTrue();

    $nonGstCompany->update([
        'settings_json' => array_merge($nonGstCompany->settings_json ?? [], ['book_mode' => 'gst']),
    ]);

    expect($nonGstCompany->fresh()->bookMode())->toBe('gst')
        ->and($nonGstCompany->fresh()->isNonGstBook())->toBeFalse();

    $nonGstCompany->update([
        'settings_json' => array_merge($nonGstCompany->settings_json ?? [], ['book_mode' => 'auto']),
    ]);

    expect($nonGstCompany->fresh()->bookMode())->toBe('non_gst')
        ->and($nonGstCompany->fresh()->isNonGstBook())->toBeTrue();
});

it('merges source_port and source_label on re-register without wiping upi_vpa, book_mode, or default ledgers', function () {
    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $guid = 'cmp-dual-preserve-'.bin2hex(random_bytes(4));

    $first = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'company_guid' => $guid,
        'company_number' => '100020',
        'name' => 'Horizon Traders',
        'gstin' => '',
        'books_from' => '2026-04-01',
        'source_port' => 9001,
        'source_label' => 'Counter 1',
    ]);

    $company = TallyCompany::findOrFail($first['tally_company_id']);

    $company->update([
        'settings_json' => array_merge($company->settings_json ?? [], [
            'upi_vpa' => 'merchant@okicici',
            'book_mode' => 'non_gst',
            'default_sales_ledger_guid' => 'led-sales-guid-01',
        ]),
    ]);

    $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'company_guid' => $guid,
        'company_number' => '100020',
        'name' => 'Horizon Traders Updated',
        'gstin' => '',
        'books_from' => '2026-04-01',
        'source_port' => 9002,
        'source_label' => 'Counter 2',
    ]);

    $company->refresh();

    expect($company->name)->toBe('Horizon Traders Updated')
        ->and($company->sourcePort())->toBe(9002)
        ->and($company->sourceLabel())->toBe('Counter 2')
        ->and($company->settings_json['upi_vpa'])->toBe('merchant@okicici')
        ->and($company->settings_json['book_mode'])->toBe('non_gst')
        ->and($company->settings_json['default_sales_ledger_guid'])->toBe('led-sales-guid-01');

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/companies/register',
        [
            'company_guid' => $guid,
            'company_number' => '100020',
            'name' => 'Horizon Traders Bad Port',
            'books_from' => '2026-04-01',
            'source_port' => 70000,
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
    )->assertStatus(422);

    $this->postJson(route('admin.tally_sync.setup.policy'), [
        'company_id' => $company->id,
        'book_mode' => 'gst',
        'upi_vpa' => 'merchant@okicici',
    ])->assertOk();

    $company->refresh();

    expect($company->bookMode())->toBe('gst')
        ->and($company->sourcePort())->toBe(9002)
        ->and($company->sourceLabel())->toBe('Counter 2');

    $this->get(route('admin.tally_sync.setup.index', ['company_id' => $company->id]))
        ->assertOk()
        ->assertSee('name="book_mode"', false)
        ->assertSee('Port 9002')
        ->assertSee('Counter 2');
});

// ============================================================================
// One-Tap Pakka And Kaccha Header Switcher And Multi-Locale Book Badges
// ============================================================================

it('renders 1-tap dual-book switcher pills for 2 to 4 companies, select fallback for 5+, and localized badges', function () {
    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $gstReg = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'name' => 'Summit GST Hardware',
        'company_number' => '200001',
        'gstin' => '08AABCU9603R1ZM',
        'source_port' => 9000,
    ]);

    $nonGstReg = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'name' => 'Summit Retail Counter',
        'company_number' => '200002',
        'gstin' => '',
        'source_port' => 9001,
    ]);

    $staffRole = Role::factory()->create([
        'permission_type' => 'custom',
        'permissions' => [
            'tally_sync',
            'tally_sync.dashboard',
            'tally_sync.preferences',
            'tally_sync.reports',
        ],
    ]);

    $staff = Admin::factory()->create([
        'role_id' => $staffRole->id,
        'status' => 1,
    ]);

    foreach ([$gstReg['tally_company_id'], $nonGstReg['tally_company_id']] as $cid) {
        TallyCompanyUserAccess::create([
            'tally_company_id' => $cid,
            'admin_id' => $staff->id,
            'role_preset' => 'owner',
            'can_view_pnl' => true,
            'can_view_balance_sheet' => true,
            'can_view_trial_balance' => true,
            'can_view_cash_bank' => true,
        ]);
    }

    $this->actingAs($staff, 'admin')
        ->postJson(route('admin.tally_sync.preferences.company'), [
            'company_id' => $gstReg['tally_company_id'],
        ])->assertOk();

    $gstDashboardHtml = $this->actingAs($staff, 'admin')
        ->get(route('admin.tally_sync.dashboard.index'))
        ->assertOk()
        ->getContent();

    expect($gstDashboardHtml)->toContain('id="tally-company-switcher"')
        ->and($gstDashboardHtml)->toContain('role="group"')
        ->and($gstDashboardHtml)->toContain('GST Books')
        ->and($gstDashboardHtml)->toContain('Port 9000')
        ->and($gstDashboardHtml)->toContain('Summit GST Hardware')
        ->and($gstDashboardHtml)->toContain('Summit Retail Counter')
        ->and($gstDashboardHtml)->toContain(':9001')
        ->and($gstDashboardHtml)->not->toContain('Non-GST Books Active');

    $this->actingAs($staff, 'admin')
        ->postJson(route('admin.tally_sync.preferences.company'), [
            'company_id' => $nonGstReg['tally_company_id'],
        ])->assertOk();

    $nonGstEnHtml = $this->actingAs($staff, 'admin')
        ->get(route('admin.tally_sync.dashboard.index'))
        ->assertOk()
        ->getContent();

    expect($nonGstEnHtml)->toContain('Non-GST Books')
        ->and($nonGstEnHtml)->toContain('Non-GST Books Active')
        ->and($nonGstEnHtml)->toContain('Port 9001');

    $this->actingAs($staff, 'admin')
        ->postJson(route('admin.tally_sync.preferences.locale'), [
            'ui_locale' => 'hi_Latn',
        ])->assertOk();

    $nonGstHinglishHtml = $this->actingAs($staff, 'admin')
        ->get(route('admin.tally_sync.dashboard.index'))
        ->assertOk()
        ->getContent();

    expect($nonGstHinglishHtml)->toContain('Kaccha · Non-GST')
        ->and($nonGstHinglishHtml)->toContain('Kaccha (Non-GST) Book Active')
        ->and($nonGstHinglishHtml)->toContain('Pakka');

    $reportsHinglishHtml = $this->actingAs($staff, 'admin')
        ->get(route('admin.tally_sync.reports.index'))
        ->assertOk()
        ->getContent();

    expect($reportsHinglishHtml)->toContain('Ye Kaccha (Non-GST) book hai — GSTR reports Pakka (GST) book mein dekhein')
        ->and($reportsHinglishHtml)->toContain('Profit &amp; Loss (Munafa-Nuksan)')
        ->and($reportsHinglishHtml)->toContain('Balance Sheet');

    $this->actingAs($staff, 'admin')
        ->postJson(route('admin.tally_sync.preferences.locale'), [
            'ui_locale' => 'hi_IN',
        ])->assertOk();

    $nonGstHindiHtml = $this->actingAs($staff, 'admin')
        ->get(route('admin.tally_sync.dashboard.index'))
        ->assertOk()
        ->getContent();

    expect($nonGstHindiHtml)->toContain('कच्चा · Non-GST')
        ->and($nonGstHindiHtml)->toContain('पोर्ट 9001')
        ->and($nonGstHindiHtml)->toContain('पक्का');

    for ($idx = 3; $idx <= 5; $idx++) {
        $extra = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
            'name' => 'Extra Branch '.$idx,
            'company_number' => '20000'.$idx,
            'gstin' => '',
            'source_port' => 9000 + $idx,
        ]);

        TallyCompanyUserAccess::create([
            'tally_company_id' => $extra['tally_company_id'],
            'admin_id' => $staff->id,
            'role_preset' => 'owner',
        ]);
    }

    $fiveCompaniesHtml = $this->actingAs($staff, 'admin')
        ->get(route('admin.tally_sync.dashboard.index'))
        ->assertOk()
        ->getContent();

    expect($fiveCompaniesHtml)->toContain('<select')
        ->and($fiveCompaniesHtml)->toContain('id="tally-company-switcher"');
});

// ============================================================================
// Non-GST Billing Composer, Outbox Validation, Clean Bill PDFs, And Hidden e-Way
// ============================================================================

it('handles non-gst composer preview and enqueue, renders clean bill estimate pdfs, and hides e-way button', function () {
    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $gstReg = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'name' => 'Classic GST Corp',
        'company_number' => '300001',
        'gstin' => '08AABCU9603R1ZM',
        'state_name' => 'Rajasthan',
        'source_port' => 9000,
    ]);

    $nonGstReg = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'name' => 'Simple Counter Traders',
        'company_number' => '300002',
        'gstin' => '',
        'state_name' => '',
        'source_port' => 9001,
    ]);

    $gstCompany = TallyCompany::findOrFail($gstReg['tally_company_id']);
    $gstCompany->update([
        'settings_json' => array_merge($gstCompany->settings_json ?? [], ['upi_vpa' => 'gstmerchant@okhdfcbank']),
    ]);

    $nonGstCompany = TallyCompany::findOrFail($nonGstReg['tally_company_id']);
    $nonGstCompany->update([
        'settings_json' => array_merge($nonGstCompany->settings_json ?? [], ['upi_vpa' => 'counter@okhdfcbank']),
    ]);

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $nonGstCompany->id,
    ])->assertOk();

    $composerHtml = $this->get(route('admin.tally_sync.vouchers.create'))
        ->assertOk()
        ->getContent();

    expect($composerHtml)->toContain(':is-non-gst-book="true"')
        ->and($composerHtml)->toContain('Non-GST Mode — Bills post cleanly without GST tax legs (0% default).');

    $nonGstItemPayload = [
        'company_id' => $nonGstCompany->id,
        'entity_type' => 'sales',
        'voucher_date' => '2026-07-10',
        'party_name' => 'Walk-in Contractor',
        'lines' => [
            [
                'stock_item_name' => 'Brass Tower Bolt 6in',
                'unit' => 'NOS',
                'qty' => 5,
                'rate' => 200,
                'gst_rate' => 0,
            ],
        ],
    ];

    $this->postJson(route('admin.tally_sync.vouchers.preview'), $nonGstItemPayload)
        ->assertOk()
        ->assertJsonPath('preview.is_balanced', true)
        ->assertJsonPath('preview.gst_mode', 'non_gst')
        ->assertJsonPath('preview.total_debit_paise', 100000)
        ->assertJsonPath('preview.total_credit_paise', 100000);

    $this->postJson(route('admin.tally_sync.vouchers.store'), $nonGstItemPayload)
        ->assertStatus(201)
        ->assertJsonPath('status', 'pending')
        ->assertJsonPath('payload.gst_mode', 'non_gst');

    $nonGstVoucher = TallyVoucher::create([
        'tally_company_id' => $nonGstCompany->id,
        'tally_guid' => 'vch-nongst-001',
        'voucher_type' => 'Sales',
        'voucher_type_parent' => 'sales',
        'voucher_number' => 'BILL-26-001',
        'voucher_date' => '2026-07-10',
        'party_name' => 'Walk-in Contractor',
        'taxable_amount' => '1000.00',
        'tax_amount' => '0.00',
        'total_amount' => '1000.00',
        'is_invoice' => true,
    ]);

    TallyVoucherLine::create([
        'tally_company_id' => $nonGstCompany->id,
        'tally_voucher_id' => $nonGstVoucher->id,
        'line_index' => 0,
        'stock_item_name' => 'Brass Tower Bolt 6in',
        'hsn_code' => '8302',
        'unit' => 'NOS',
        'actual_qty' => '5.0000',
        'billed_qty' => '5.0000',
        'rate' => '200.0000',
        'gst_rate' => '0.00',
        'amount' => '1000.00',
    ]);

    TallyVoucherLedgerEntry::create([
        'tally_company_id' => $nonGstCompany->id,
        'tally_voucher_id' => $nonGstVoucher->id,
        'entry_index' => 0,
        'ledger_name' => 'Walk-in Contractor',
        'is_party_ledger' => true,
        'is_debit' => true,
        'signed_amount' => '-1000.00',
    ]);

    $nonGstViewHtml = $this->get(route('admin.tally_sync.vouchers.view', $nonGstVoucher->id))
        ->assertOk()
        ->getContent();

    expect($nonGstViewHtml)->not->toContain(route('admin.tally_sync.vouchers.eway_json', $nonGstVoucher->id))
        ->and($nonGstViewHtml)->not->toContain('Export NIC e-Way Bill JSON');

    $pdfService = app(PdfRendererService::class);

    foreach (['classic', 'modern', 'simple'] as $template) {
        $htmlEn = $pdfService->renderInvoiceHtml($nonGstCompany, $nonGstVoucher, $template, 'en');

        expect($htmlEn)->toContain('BILL / ESTIMATE')
            ->and($htmlEn)->not->toContain('TAX INVOICE')
            ->and($htmlEn)->not->toContain('GSTIN:')
            ->and($htmlEn)->not->toContain('HSN/SAC')
            ->and($htmlEn)->toContain('data:image/svg+xml;base64,');

        $pdfBytes = $pdfService->renderInvoicePdf($nonGstCompany, $nonGstVoucher, $template, 'en');
        expect(str_starts_with($pdfBytes, '%PDF-'))->toBeTrue();
    }

    $htmlHinglish = $pdfService->renderInvoiceHtml($nonGstCompany, $nonGstVoucher, 'classic', 'hi_Latn');
    expect($htmlHinglish)->toContain('KACCHA BILL / ESTIMATE')
        ->and($htmlHinglish)->not->toContain('TAX INVOICE');

    $htmlHindi = $pdfService->renderInvoiceHtml($nonGstCompany, $nonGstVoucher, 'classic', 'hi_IN');
    expect($htmlHindi)->toContain('बिल / एस्टीमेट')
        ->and($htmlHindi)->not->toContain('TAX INVOICE');

    $thermalHtml = $pdfService->renderThermalHtml($nonGstCompany, $nonGstVoucher, 80, 'en');
    expect($thermalHtml)->toContain('BILL / ESTIMATE')
        ->and($thermalHtml)->not->toContain('GSTIN:')
        ->and($thermalHtml)->toContain('data:image/svg+xml;base64,');

    $gstVoucher = TallyVoucher::create([
        'tally_company_id' => $gstCompany->id,
        'tally_guid' => 'vch-gst-001',
        'voucher_type' => 'Sales',
        'voucher_type_parent' => 'sales',
        'voucher_number' => 'GST-26-009',
        'voucher_date' => '2026-07-10',
        'party_name' => 'Reg Buyer Pvt Ltd',
        'party_gstin' => '08AABCU9603R1ZN',
        'place_of_supply' => 'Rajasthan',
        'taxable_amount' => '1000.00',
        'tax_amount' => '180.00',
        'total_amount' => '1180.00',
        'is_invoice' => true,
    ]);

    TallyVoucherLine::create([
        'tally_company_id' => $gstCompany->id,
        'tally_voucher_id' => $gstVoucher->id,
        'line_index' => 0,
        'stock_item_name' => 'SS Mortise Lock',
        'hsn_code' => '8301',
        'unit' => 'NOS',
        'actual_qty' => '2.0000',
        'billed_qty' => '2.0000',
        'rate' => '500.0000',
        'gst_rate' => '18.00',
        'amount' => '1000.00',
    ]);

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $gstCompany->id,
    ])->assertOk();

    $gstViewHtml = $this->get(route('admin.tally_sync.vouchers.view', $gstVoucher->id))
        ->assertOk()
        ->getContent();

    expect($gstViewHtml)->toContain(route('admin.tally_sync.vouchers.eway_json', $gstVoucher->id))
        ->and($gstViewHtml)->toContain('Export NIC e-Way Bill JSON');

    $gstClassicHtml = $pdfService->renderInvoiceHtml($gstCompany, $gstVoucher, 'classic', 'en');
    expect($gstClassicHtml)->toContain('TAX INVOICE')
        ->and($gstClassicHtml)->toContain('GSTIN: 08AABCU9603R1ZM')
        ->and($gstClassicHtml)->toContain('HSN/SAC')
        ->and($gstClassicHtml)->not->toContain('BILL / ESTIMATE');
});
