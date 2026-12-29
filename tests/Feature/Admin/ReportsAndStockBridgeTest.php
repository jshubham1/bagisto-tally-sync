<?php

use Illuminate\Support\Facades\DB;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use OpenTally\BagistoTallySync\Models\TallyReportSnapshot;
use OpenTally\BagistoTallySync\Models\TallyStockItem;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use OpenTally\BagistoTallySync\Models\TallyVoucherLine;
use Webkul\Product\Models\Product;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

// ============================================================================
// Hub 4 Financial, Inventory & GST Reports And Capability Gating
// ============================================================================

it('renders authoritative snapshots, multi-axis registers, gst exports, monthly pdf, and enforces report rbac', function () {
    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $company->id,
    ])->assertOk();

    $pnlPayload = json_encode(['net_profit_paise' => 250000, 'gross_sales_paise' => 1500000], JSON_THROW_ON_ERROR);

    TallyReportSnapshot::create([
        'tally_company_id' => $company->id,
        'report_key_hash' => hash('sha256', 'profit_and_loss|2026-04-01|2027-03-31'),
        'report_type' => 'profit_and_loss',
        'period_from' => '2026-04-01',
        'period_to' => '2027-03-31',
        'alt_mst_id' => 10,
        'alt_vch_id' => 25,
        'payload_json' => $pnlPayload,
        'is_balanced' => true,
        'checksum_sha256' => hash('sha256', $pnlPayload),
        'fetched_at' => now(),
    ]);

    $voucher = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'vch-rpt-001',
        'voucher_type' => 'Sales',
        'voucher_type_parent' => 'sales',
        'voucher_number' => 'INV-RPT-1',
        'voucher_date' => '2026-06-20',
        'party_name' => 'Metro Interior Works',
        'party_gstin' => '08AABCU9603R1ZM',
        'place_of_supply' => 'Rajasthan',
        'taxable_amount' => '5000.00',
        'tax_amount' => '900.00',
        'total_amount' => '5900.00',
    ]);

    TallyVoucherLine::create([
        'tally_company_id' => $company->id,
        'tally_voucher_id' => $voucher->id,
        'line_index' => 0,
        'stock_item_guid' => 'item-rpt-1',
        'stock_item_name' => 'Hydraulic Door Closer',
        'hsn_code' => '8302',
        'unit' => 'NOS',
        'billed_qty' => '5.0000',
        'rate' => '1000.0000',
        'gst_rate' => '18.00',
        'amount' => '5000.00',
    ]);

    $this->get(route('admin.tally_sync.reports.index'))->assertOk();

    $this->get(route('admin.tally_sync.reports.show', 'profit_and_loss'))
        ->assertOk()
        ->assertSee('2,500.00')
        ->assertDontSee('<pre', false);

    $this->get(route('admin.tally_sync.reports.show', ['reportType' => 'voucher_register', 'axis' => 'party']))
        ->assertOk()
        ->assertSee('Metro Interior Works');

    $this->get(route('admin.tally_sync.reports.show', 'gst_summary'))
        ->assertOk()
        ->assertSee('8302');

    $this->get(route('admin.tally_sync.reports.export', ['reportType' => 'gst_summary', 'format' => 'csv', 'section' => 'hsn']))
        ->assertOk()
        ->assertSee('8302');

    $this->get(route('admin.tally_sync.reports.export', ['reportType' => 'gst_summary', 'format' => 'json']))
        ->assertOk()
        ->assertJsonStructure(['gstr1', 'gstr2', 'gstr3b', 'hsn_summary']);

    $monthlyPdf = $this->get(route('admin.tally_sync.reports.export', [
        'reportType' => 'monthly_business_report',
        'format' => 'pdf',
    ]));

    $monthlyPdf->assertOk();
    expect(str_starts_with((string) $monthlyPdf->getContent(), '%PDF-'))->toBeTrue();

    $this->postJson(route('admin.tally_sync.reports.refresh', ['company_id' => $company->id]))
        ->assertOk()
        ->assertJsonPath('status', 'queued');

    $salesRole = Role::factory()->create([
        'permission_type' => 'custom',
        'permissions' => ['tally_sync', 'tally_sync.reports'],
    ]);

    $salesStaff = Admin::factory()->create(['role_id' => $salesRole->id, 'status' => 1]);

    TallyCompanyUserAccess::create([
        'tally_company_id' => $company->id,
        'admin_id' => $salesStaff->id,
        'role_preset' => 'sales_staff',
        'can_view_pnl' => false,
    ]);

    $this->actingAs($salesStaff, 'admin')
        ->get(route('admin.tally_sync.reports.show', ['reportType' => 'profit_and_loss', 'company_id' => $company->id]))
        ->assertStatus(403);
});

// ============================================================================
// Hub 5 Live Stock DataGrid, Movement Register, Opt-In SKU Mapper, Price Gate
// ============================================================================

it('serves stock datagrid smart filters, movement register, leaf-sku opt-in mapping, dry-run, and price override gate', function () {
    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $company->id,
    ])->assertOk();

    $inStock = TallyStockItem::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'stk-in-001',
        'name' => 'Brass Hinge 4in',
        'part_no' => 'BH-400',
        'stock_group_name' => 'Hinges',
        'base_unit' => 'NOS',
        'hsn_code' => '8302',
        'gst_rate' => '18.00',
        'closing_qty' => '25.0000',
        'closing_rate' => '120.0000',
        'closing_value' => '3000.00',
    ]);

    TallyStockItem::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'stk-neg-002',
        'name' => 'Negative Stock Bolt',
        'closing_qty' => '-4.0000',
        'closing_value' => '-200.00',
    ]);

    $familyId = (int) DB::table('attribute_families')->value('id');

    $simpleProduct = Product::create([
        'type' => 'simple',
        'attribute_family_id' => $familyId,
        'sku' => 'BH-400',
    ]);

    $configProduct = Product::create([
        'type' => 'configurable',
        'attribute_family_id' => $familyId,
        'sku' => 'BH-PARENT',
    ]);

    $this->get(route('admin.tally_sync.stock.index'))->assertOk();

    $this->getJson(
        route('admin.tally_sync.stock.index', ['company_id' => $company->id, 'stock_filter' => 'negative_stock']),
        ['X-Requested-With' => 'XMLHttpRequest']
    )
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    $this->get(route('admin.tally_sync.stock.movement', $inStock->id))
        ->assertOk()
        ->assertSee('Brass Hinge 4in');

    $this->get(route('admin.tally_sync.stock.mapping.index'))
        ->assertOk()
        ->assertSee('BH-400');

    $this->postJson(route('admin.tally_sync.stock.mapping.store'), [
        'company_id' => $company->id,
        'tally_stock_item_id' => $inStock->id,
        'product_id' => $configProduct->id,
    ])->assertStatus(422);

    $mapped = $this->postJson(route('admin.tally_sync.stock.mapping.store'), [
        'company_id' => $company->id,
        'tally_stock_item_id' => $inStock->id,
        'product_id' => $simpleProduct->id,
        'qty_multiplier' => 2,
        'sync_stock_enabled' => true,
    ])->assertStatus(201);

    expect($mapped->json('mapping.sync_price_enabled'))->toBeFalse();

    $this->postJson(route('admin.tally_sync.stock.mapping.sync'), [
        'company_id' => $company->id,
        'auto_sync_stock' => true,
        'dry_run' => true,
    ])->assertOk()
        ->assertJsonPath('dry_run', true)
        ->assertJsonPath('changes.0.proposed_qty', 50);

    $customRole = Role::factory()->create([
        'permission_type' => 'custom',
        'permissions' => ['tally_sync', 'tally_sync.stock', 'tally_sync.stock.mapping', 'tally_sync.price_override'],
    ]);

    $nonSuperAdmin = Admin::factory()->create(['role_id' => $customRole->id, 'status' => 1]);

    TallyCompanyUserAccess::create([
        'tally_company_id' => $company->id,
        'admin_id' => $nonSuperAdmin->id,
        'role_preset' => 'owner',
    ]);

    $this->actingAs($nonSuperAdmin, 'admin')
        ->postJson(route('admin.tally_sync.stock.price_override'), [
            'company_id' => $company->id,
            'auto_sync_price' => true,
        ])
        ->assertStatus(403);

    $this->actingAs($superAdmin, 'admin')
        ->postJson(route('admin.tally_sync.stock.price_override'), [
            'company_id' => $company->id,
            'auto_sync_price' => true,
        ])
        ->assertOk()
        ->assertJsonPath('updated', true);
});
