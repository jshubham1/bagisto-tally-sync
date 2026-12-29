<?php

use Illuminate\Support\Facades\Storage;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyBackupSnapshot;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use OpenTally\BagistoTallySync\Models\TallySyncRun;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

// ============================================================================
// Hub 2 Pairing Console, Live Status Poll, And Safe Company Power Settings
// ============================================================================

it('generates pairing codes with local bridge deep links, serves live status poll, and saves company policies', function () {
    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    TallySyncRun::create([
        'tally_company_id' => $company->id,
        'tally_agent_id' => $paired['agent_id'],
        'idempotency_key' => 'sync-run-grid-1',
        'payload_hash' => hash('sha256', 'sample'),
        'run_type' => 'vouchers',
        'status' => 'completed',
        'rows_received' => 12,
        'rows_upserted' => 12,
        'rows_deleted' => 0,
        'duration_ms' => 240,
    ]);

    $this->get(route('admin.tally_sync.setup.index'))
        ->assertOk()
        ->assertSee('Connector &amp; Pairing Setup', false);

    $activeBefore = (int) $this->getJson(route('admin.tally_sync.setup.status'))
        ->assertOk()
        ->json('active_pairing_codes');

    $pairResp = $this->postJson(route('admin.tally_sync.setup.pair_code'), [
        'agent_label' => 'Billing Counter 2',
    ])->assertStatus(201);

    $code = (string) $pairResp->json('code');

    expect($code)->toMatch('/^[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/')
        ->and((string) $pairResp->json('deep_link'))->toContain('http://127.0.0.1:19450/pair?')
        ->and((string) $pairResp->json('pair_string'))->toContain('|'.$code);

    $this->getJson(route('admin.tally_sync.setup.status'))
        ->assertOk()
        ->assertJsonPath('active_pairing_codes', $activeBefore + 1)
        ->assertJsonStructure(['agents', 'companies']);

    $this->postJson(route('admin.tally_sync.setup.force_sync'), [
        'company_id' => $company->id,
        'action' => 'reports',
    ])->assertOk()
        ->assertJsonPath('status', 'queued');

    $company->refresh();

    expect($company->report_refresh_requested_at)->not->toBeNull();

    $this->getJson(
        route('admin.tally_sync.setup.sync_runs', ['company_id' => $company->id]),
        ['X-Requested-With' => 'XMLHttpRequest']
    )
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    $this->postJson(route('admin.tally_sync.setup.policy'), [
        'company_id' => $company->id,
        'min_writable_date' => '2026-05-01',
        'is_sandbox' => true,
        'upi_vpa' => 'merchant@okaxis',
        'voucher_modes' => [
            'sales' => 'regular',
            'quotation' => 'regular',
        ],
    ])->assertOk();

    $company->refresh();

    expect($company->min_writable_date?->format('Y-m-d'))->toBe('2026-05-01')
        ->and($company->is_sandbox)->toBeTrue()
        ->and($company->write_policy_json['voucher_modes']['sales'])->toBe('regular')
        ->and($company->write_policy_json['voucher_modes']['quotation'])->toBe('optional')
        ->and($company->settings_json['upi_vpa'])->toBe('merchant@okaxis');
});

// ============================================================================
// Super-Admin Danger Gates: Token Rotate, Agent Revoke, And Company Purge
// ============================================================================

it('blocks non-super-admin staff with 403 on token rotate, revoke, and purge while allowing super admin', function () {
    Storage::fake('private');

    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $customRole = Role::factory()->create([
        'permission_type' => 'custom',
        'permissions' => [
            'tally_sync',
            'tally_sync.setup',
            'tally_sync.advanced_settings',
            'tally_sync.purge',
        ],
    ]);

    $ownerStaff = Admin::factory()->create([
        'role_id' => $customRole->id,
        'status' => 1,
    ]);

    TallyCompanyUserAccess::create([
        'tally_company_id' => $company->id,
        'admin_id' => $ownerStaff->id,
        'role_preset' => 'owner',
        'can_manage_backups' => true,
    ]);

    $this->actingAs($ownerStaff, 'admin')
        ->postJson(route('admin.tally_sync.setup.rotate_token', $paired['agent_id']))
        ->assertStatus(403);

    $this->actingAs($ownerStaff, 'admin')
        ->postJson(route('admin.tally_sync.setup.revoke_agent', $paired['agent_id']))
        ->assertStatus(403);

    $this->actingAs($ownerStaff, 'admin')
        ->deleteJson(route('admin.tally_sync.companies.purge', $company->id))
        ->assertStatus(403);

    $this->actingAs($superAdmin, 'admin')
        ->postJson(route('admin.tally_sync.setup.rotate_token', $paired['agent_id']))
        ->assertOk()
        ->assertJsonPath('rotation_requested', true);

    $this->actingAs($superAdmin, 'admin')
        ->postJson(route('admin.tally_sync.setup.revoke_agent', $paired['agent_id']))
        ->assertOk()
        ->assertJsonPath('status', 'revoked');

    expect(TallyAgent::findOrFail($paired['agent_id'])->status)->toBe('revoked');

    Storage::disk('private')->put('tally-backups/purge-test.otbak', 'ciphertext');

    TallyBackupSnapshot::create([
        'tally_company_id' => $company->id,
        'backup_uuid' => '44444444-5555-6666-7777-888888888888',
        'status' => 'verified',
        'snapshot_method' => 'quiescent_verified',
        'retention_tier' => 'daily',
        'storage_disk' => 'private',
        'storage_path' => 'tally-backups/purge-test.otbak',
        'upload_mode' => 'relay',
        'chunk_size_bytes' => 8388608,
        'total_chunks' => 1,
        'company_folder_number' => '100001',
        'key_fingerprint' => 'abcdef0123456789',
    ]);

    $this->actingAs($superAdmin, 'admin')
        ->deleteJson(route('admin.tally_sync.companies.purge', $company->id))
        ->assertOk()
        ->assertJsonPath('deleted_blobs', 1);

    expect(TallyCompany::find($company->id))->toBeNull()
        ->and(Storage::disk('private')->exists('tally-backups/purge-test.otbak'))->toBeFalse();
});
