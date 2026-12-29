<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyLedger;
use OpenTally\BagistoTallySync\Models\TallyOutstandingBill;
use OpenTally\BagistoTallySync\Models\TallyPartyNote;
use OpenTally\BagistoTallySync\Models\TallyReportSnapshot;
use OpenTally\BagistoTallySync\Models\TallyStockItem;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use OpenTally\BagistoTallySync\Models\TallyVoucherLedgerEntry;
use OpenTally\BagistoTallySync\Models\TallyVoucherLine;
use OpenTally\BagistoTallySync\Services\AgeingService;
use OpenTally\BagistoTallySync\Services\AnalyticsService;
use OpenTally\BagistoTallySync\Services\ReportSnapshotService;
use OpenTally\BagistoTallySync\Support\GstValidator;

beforeEach(function () {
    Cache::flush();
});

// ============================================================================
// Livekeeping Analytics, db_grammar Queries, Inactive Detection, And Books GST
// ============================================================================

it('computes 360 KPIs, Indian FY windows, comparative series, top/inactive analytics, expenses, and GSTR summaries', function () {
    $paired = $this->pairTestAgent();

    $rjGstin = '08AABCU9603R1Z'.GstValidator::computeChecksum('08AABCU9603R1Z');
    $dlGstin = '07AAACR5055K1Z'.GstValidator::computeChecksum('07AAACR5055K1Z');

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'gstin' => $rjGstin,
        'state_name' => 'Rajasthan',
    ]);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    TallyLedger::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'led-cust-1',
        'name' => 'Alpha Builders',
        'parent_group' => 'Sundry Debtors',
        'primary_group' => 'sundry_debtors',
        'gstin' => $rjGstin,
        'closing_balance' => '-15000.00',
    ]);

    TallyLedger::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'led-cust-idle',
        'name' => 'Dormant Traders',
        'parent_group' => 'Sundry Debtors',
        'primary_group' => 'sundry_debtors',
        'closing_balance' => '-2000.00',
    ]);

    TallyLedger::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'led-supp-1',
        'name' => 'Prime Steel India',
        'parent_group' => 'Sundry Creditors',
        'primary_group' => 'sundry_creditors',
        'gstin' => $dlGstin,
        'closing_balance' => '8000.00',
    ]);

    TallyLedger::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'led-exp-direct',
        'name' => 'Freight Inward',
        'parent_group' => 'Direct Expenses',
        'primary_group' => 'expenses',
        'closing_balance' => '-1200.00',
    ]);

    TallyLedger::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'led-exp-indirect',
        'name' => 'Shop Electricity',
        'parent_group' => 'Indirect Expenses',
        'primary_group' => 'expenses',
        'closing_balance' => '-800.00',
    ]);

    TallyStockItem::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'si-fast',
        'name' => 'Mortise Lock SS',
        'closing_qty' => '50.0000',
        'closing_value' => '25000.00',
    ]);

    TallyStockItem::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'si-slow',
        'name' => 'Antique Door Knocker',
        'closing_qty' => '12.0000',
        'closing_value' => '9600.00',
    ]);

    $saleVch = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'vch-sale-1',
        'voucher_type' => 'Sales',
        'voucher_type_parent' => 'sales',
        'voucher_number' => 'INV-001',
        'voucher_date' => '2026-05-10',
        'party_ledger_guid' => 'led-cust-1',
        'party_name' => 'Alpha Builders',
        'party_gstin' => $rjGstin,
        'place_of_supply' => 'Rajasthan',
        'taxable_amount' => '10000.00',
        'tax_amount' => '1800.00',
        'total_amount' => '11800.00',
        'is_invoice' => true,
    ]);

    TallyVoucherLine::create([
        'tally_company_id' => $company->id,
        'tally_voucher_id' => $saleVch->id,
        'line_index' => 0,
        'stock_item_guid' => 'si-fast',
        'stock_item_name' => 'Mortise Lock SS',
        'hsn_code' => '830140',
        'unit' => 'NOS',
        'billed_qty' => '10.0000',
        'rate' => '1000.0000',
        'gst_rate' => '18.00',
        'amount' => '10000.00',
    ]);

    TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'vch-sale-optional-ignored',
        'voucher_type' => 'Sales',
        'voucher_type_parent' => 'sales',
        'voucher_number' => 'OPT-001',
        'voucher_date' => '2026-05-12',
        'party_ledger_guid' => 'led-cust-1',
        'party_name' => 'Alpha Builders',
        'total_amount' => '99999.00',
        'is_optional' => true,
    ]);

    TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'vch-pur-1',
        'voucher_type' => 'Purchase',
        'voucher_type_parent' => 'purchase',
        'voucher_number' => 'PUR-001',
        'voucher_date' => '2026-05-14',
        'party_ledger_guid' => 'led-supp-1',
        'party_name' => 'Prime Steel India',
        'party_gstin' => $dlGstin,
        'place_of_supply' => 'Delhi',
        'taxable_amount' => '5000.00',
        'tax_amount' => '900.00',
        'total_amount' => '5900.00',
    ]);

    $expVch = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'vch-pay-exp',
        'voucher_type' => 'Payment',
        'voucher_type_parent' => 'payment',
        'voucher_number' => 'PAY-001',
        'voucher_date' => '2026-05-15',
        'total_amount' => '2000.00',
    ]);

    TallyVoucherLedgerEntry::create([
        'tally_company_id' => $company->id,
        'tally_voucher_id' => $expVch->id,
        'entry_index' => 0,
        'ledger_guid' => 'led-exp-direct',
        'ledger_name' => 'Freight Inward',
        'is_debit' => true,
        'signed_amount' => '-1200.00',
    ]);

    TallyVoucherLedgerEntry::create([
        'tally_company_id' => $company->id,
        'tally_voucher_id' => $expVch->id,
        'entry_index' => 1,
        'ledger_guid' => 'led-exp-indirect',
        'ledger_name' => 'Shop Electricity',
        'is_debit' => true,
        'signed_amount' => '-800.00',
    ]);

    TallyPartyNote::create([
        'tally_company_id' => $company->id,
        'ledger_guid' => 'led-cust-1',
        'note_type' => 'promise_to_pay',
        'body' => 'Promised NEFT by Friday',
        'next_followup_date' => '2026-05-22',
    ]);

    $analytics = app(AnalyticsService::class);

    $fy = $analytics->resolveIndianFyRange(null, null, null, Carbon::parse('2026-02-15'));
    expect($fy)->toBe([
        'from' => '2025-04-01',
        'to' => '2026-03-31',
        'fy_label' => 'FY 2025-26',
    ]);

    $kpis = $analytics->dashboardKpis($company->id, '2026-04-01', '2027-03-31');

    expect($kpis['sales']['amount_paise'])->toBe(1180000)
        ->and($kpis['purchase']['amount_paise'])->toBe(590000)
        ->and($kpis['expenses']['direct_paise'])->toBe(120000)
        ->and($kpis['expenses']['indirect_paise'])->toBe(80000)
        ->and($kpis['receivables']['amount_paise'])->toBe(1700000)
        ->and($kpis['payables']['amount_paise'])->toBe(800000);

    $series = $analytics->comparativeSeries($company->id, '2026-04-01', '2027-03-31', 'month');
    expect($series)->toHaveCount(1)
        ->and($series[0]['period'])->toBe('2026-05')
        ->and($series[0]['sales_paise'])->toBe(1180000)
        ->and($series[0]['purchase_paise'])->toBe(590000);

    expect($analytics->topCustomers($company->id, '2026-04-01', '2027-03-31')[0]['party_name'])->toBe('Alpha Builders')
        ->and($analytics->topSuppliers($company->id, '2026-04-01', '2027-03-31')[0]['party_name'])->toBe('Prime Steel India')
        ->and($analytics->topItems($company->id, '2026-04-01', '2027-03-31')[0]['stock_item_name'])->toBe('Mortise Lock SS');

    $inactiveCusts = $analytics->inactiveCustomers($company->id, 30, '2026-05-25');
    expect(array_column($inactiveCusts, 'ledger_guid'))->toBe(['led-cust-idle']);

    $inactiveItems = $analytics->inactiveItems($company->id, 30, '2026-05-25');
    expect(array_column($inactiveItems, 'stock_item_guid'))->toBe(['si-slow']);

    $profile = $analytics->partyProfile360($company->id, 'led-cust-1', '2026-04-01', '2027-03-31');
    expect($profile['notes'])->toHaveCount(1)
        ->and($profile['monthly_trend'])->toHaveCount(1);

    $gst = $analytics->gstSummary($company->id, '2026-04-01', '2027-03-31');
    expect($gst['gstr1']['totals']['cgst_paise'])->toBe(90000)
        ->and($gst['gstr1']['totals']['sgst_paise'])->toBe(90000)
        ->and($gst['gstr2']['totals']['igst_paise'])->toBe(90000)
        ->and($gst['gstr3b']['net_total_payable_paise'])->toBe(90000)
        ->and($gst['hsn_summary'][0]['hsn_code'])->toBe('830140');

    $csv = $analytics->exportGstCsv($company->id, '2026-04-01', '2027-03-31', 'gstr1');
    expect($csv)->toContain('INV-001')
        ->and($csv)->toContain('Alpha Builders');

    $json = $analytics->exportGstJson($company->id, '2026-04-01', '2027-03-31');
    expect(json_decode($json, true)['gstr3b']['net_total_payable_paise'])->toBe(90000);
});

// ============================================================================
// Customizable-Slab Ageing And Exact On Account Calculation + Report Snapshots
// ============================================================================

it('computes customizable ageing slabs with exact On Account residual and reads report snapshots', function () {
    $paired = $this->pairTestAgent();

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    TallyLedger::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'led-age-1',
        'name' => 'Apex Interiors',
        'parent_group' => 'Sundry Debtors',
        'primary_group' => 'sundry_debtors',
        'closing_balance' => '-12500.00',
    ]);

    TallyOutstandingBill::create([
        'tally_company_id' => $company->id,
        'bill_key_hash' => hash('sha256', 'bill-not-due'),
        'ledger_guid' => 'led-age-1',
        'party_name' => 'Apex Interiors',
        'bill_name' => 'INV-FUTURE',
        'bill_date' => '2026-05-20',
        'due_date' => '2026-06-20',
        'bill_type' => 'receivable',
        'opening_amount' => '-4000.00',
        'pending_amount' => '-4000.00',
        'is_debit' => true,
        'snapshot_batch_id' => 'snap-1',
    ]);

    TallyOutstandingBill::create([
        'tally_company_id' => $company->id,
        'bill_key_hash' => hash('sha256', 'bill-45d'),
        'ledger_guid' => 'led-age-1',
        'party_name' => 'Apex Interiors',
        'bill_name' => 'INV-OLD',
        'bill_date' => '2026-03-15',
        'due_date' => '2026-04-15',
        'bill_type' => 'receivable',
        'opening_amount' => '-6000.00',
        'pending_amount' => '-6000.00',
        'is_debit' => true,
        'snapshot_batch_id' => 'snap-1',
    ]);

    $ageingService = app(AgeingService::class);

    $report = $ageingService->computeAgeing($company->id, 'receivable', '2026-05-30');

    expect($report['parties'])->toHaveCount(1)
        ->and($report['parties'][0]['closing_balance_paise'])->toBe(-1250000)
        ->and($report['parties'][0]['bills_pending_paise'])->toBe(-1000000)
        ->and($report['parties'][0]['on_account_paise'])->toBe(-250000)
        ->and($report['parties'][0]['buckets']['not_due'])->toBe(-400000)
        ->and($report['parties'][0]['buckets']['31_60'])->toBe(-600000);

    $payloadJson = json_encode(['net_profit_paise' => 123456], JSON_THROW_ON_ERROR);

    TallyReportSnapshot::create([
        'tally_company_id' => $company->id,
        'report_key_hash' => hash('sha256', 'profit_and_loss|2026-04-01|2027-03-31'),
        'report_type' => 'profit_and_loss',
        'period_from' => '2026-04-01',
        'period_to' => '2027-03-31',
        'alt_mst_id' => 10,
        'alt_vch_id' => 50,
        'payload_json' => $payloadJson,
        'is_balanced' => true,
        'checksum_sha256' => hash('sha256', $payloadJson),
        'fetched_at' => now(),
    ]);

    $reportService = app(ReportSnapshotService::class);

    $latest = $reportService->getLatestSnapshot($company->id, 'profit_and_loss');

    expect($latest)->not->toBeNull()
        ->and($latest['checksum_valid'])->toBeTrue()
        ->and($latest['payload']['net_profit_paise'])->toBe(123456);

    $available = $reportService->listAvailableSnapshots($company->id);
    expect($available)->toHaveKey('profit_and_loss')
        ->and($available)->toHaveKey('balance_sheet')
        ->and($available['profit_and_loss'])->not->toBeNull()
        ->and($available['balance_sheet'])->toBeNull();
});
