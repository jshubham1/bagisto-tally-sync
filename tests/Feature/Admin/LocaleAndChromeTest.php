<?php

use Illuminate\Support\Facades\Route;
use OpenTally\BagistoTallySync\Contracts\TallyCatalogBridgeContract;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

// ============================================================================
// ACL Completeness Across Every TallySync Admin Route
// ============================================================================

it('registers every admin.tally_sync route in package acl config so bouncer never falsely 401s', function () {
    $aclRoutes = [];

    foreach ((array) config('acl', []) as $entry) {
        $routes = $entry['route'] ?? [];

        if (is_string($routes)) {
            $aclRoutes[] = $routes;
        } elseif (is_array($routes)) {
            foreach ($routes as $routeName) {
                $aclRoutes[] = (string) $routeName;
            }
        }
    }

    $aclRouteSet = array_flip($aclRoutes);

    $missing = [];

    foreach (Route::getRoutes() as $route) {
        $name = $route->getName();

        if (
            is_string($name)
            && str_starts_with($name, 'admin.tally_sync.')
            && ! isset($aclRouteSet[$name])
        ) {
            $missing[] = $name;
        }
    }

    expect($missing)->toBeEmpty();
});

// ============================================================================
// Three-Locale Switcher, Sandbox Banner, Company Switcher, And Dashboard Pulse
// ============================================================================

it('switches en, hinglish with html lang en, and hindi natively while rendering chrome and dashboard kpis', function () {
    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $companyA = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'name' => 'Alpha Industrial Traders',
        'company_number' => '100001',
    ]);

    $companyModelA = TallyCompany::findOrFail($companyA['tally_company_id']);
    $companyModelA->update([
        'is_sandbox' => true,
        'last_synced_at' => now(),
    ]);

    TallyAgent::where('id', $paired['agent_id'])->update([
        'status' => 'online',
        'last_heartbeat_at' => now(),
    ]);

    TallyVoucher::create([
        'tally_company_id' => $companyModelA->id,
        'tally_guid' => 'vch-dash-001',
        'voucher_type' => 'Sales',
        'voucher_type_parent' => 'sales',
        'voucher_number' => 'INV-001',
        'voucher_date' => now('Asia/Kolkata')->format('Y-m-d'),
        'party_name' => 'North Star Builders',
        'total_amount' => '11800.00',
        'taxable_amount' => '10000.00',
        'tax_amount' => '1800.00',
        'is_invoice' => true,
    ]);

    $this->app->bind(TallyCatalogBridgeContract::class, static fn () => new class implements TallyCatalogBridgeContract
    {
        /**
         * Handle synced stock notifications in test bridge.
         */
        public function onStockSynced(int $companyId, array $affectedProductIds, array $changedAttributes = []): void {}

        /**
         * Return mock demand stock alerts for dashboard rendering.
         *
         * @return array<int, array<string, mixed>>
         */
        public function getDemandStockAlerts(int $companyId): array
        {
            return [
                ['name' => 'Brass Door Handle 12in', 'closing_qty' => 2, 'demand_count' => 19],
            ];
        }
    });

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $companyModelA->id,
    ])->assertOk();

    $singleCompanyHtml = $this->get(route('admin.tally_sync.dashboard.index'));

    $singleCompanyHtml->assertOk()
        ->assertSee('lang="en"', false)
        ->assertSee('SANDBOX')
        ->assertSee('Live Sync Active')
        ->assertSee('Brass Door Handle 12in');

    $this->post(route('admin.tally_sync.preferences.locale'), [
        'ui_locale' => 'hi_Latn',
    ])->assertRedirect();

    $hinglishHtml = $this->get(route('admin.tally_sync.dashboard.index'));

    $hinglishHtml->assertOk()
        ->assertSee('lang="en"', false)
        ->assertSee('Tally Live Hisab-Kitab')
        ->assertSee('TEST COMPANY MODE');

    $this->post(route('admin.tally_sync.preferences.locale'), [
        'ui_locale' => 'hi_IN',
    ])->assertRedirect();

    $hindiHtml = $this->get(route('admin.tally_sync.dashboard.index'));

    $hindiHtml->assertOk()
        ->assertSee('lang="hi_IN"', false)
        ->assertSee('टैली लाइव हिसाब-किताब');

    $companyB = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'name' => 'Beta Distribution LLP',
        'company_number' => '100002',
    ]);

    $switcherRole = Role::factory()->create([
        'permission_type' => 'custom',
        'permissions' => ['tally_sync', 'tally_sync.dashboard', 'tally_sync.preferences'],
    ]);

    $switcherStaff = Admin::factory()->create([
        'role_id' => $switcherRole->id,
        'status' => 1,
    ]);

    TallyCompanyUserAccess::create([
        'tally_company_id' => $companyModelA->id,
        'admin_id' => $switcherStaff->id,
        'role_preset' => 'owner',
    ]);

    $this->actingAs($switcherStaff, 'admin')
        ->get(route('admin.tally_sync.dashboard.index'))
        ->assertOk()
        ->assertDontSee('id="tally-company-switcher"', false);

    TallyCompanyUserAccess::create([
        'tally_company_id' => $companyB['tally_company_id'],
        'admin_id' => $switcherStaff->id,
        'role_preset' => 'owner',
    ]);

    $this->actingAs($switcherStaff, 'admin')
        ->get(route('admin.tally_sync.dashboard.index'))
        ->assertOk()
        ->assertSee('id="tally-company-switcher"', false)
        ->assertSee('Alpha Industrial Traders')
        ->assertSee('Beta Distribution LLP');

    $this->actingAs($superAdmin, 'admin')
        ->postJson(route('admin.tally_sync.preferences.company'), [
            'company_id' => $companyB['tally_company_id'],
        ])->assertOk()
        ->assertJsonPath('company_id', $companyB['tally_company_id']);

    $this->getJson(route('admin.tally_sync.dashboard.stats'))
        ->assertOk()
        ->assertJsonStructure(['period', 'kpis', 'series', 'insights', 'demandAlerts']);

    $restrictedRole = Role::factory()->create([
        'permission_type' => 'custom',
        'permissions' => ['tally_sync', 'tally_sync.dashboard', 'tally_sync.preferences'],
    ]);

    $restrictedStaff = Admin::factory()->create([
        'role_id' => $restrictedRole->id,
        'status' => 1,
    ]);

    TallyCompanyUserAccess::create([
        'tally_company_id' => $companyModelA->id,
        'admin_id' => $restrictedStaff->id,
        'role_preset' => 'viewer',
    ]);

    $this->actingAs($restrictedStaff, 'admin')
        ->postJson(route('admin.tally_sync.preferences.company'), [
            'company_id' => $companyB['tally_company_id'],
        ])
        ->assertStatus(403);
});
