<?php

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use OpenTally\BagistoTallySync\Models\TallyBackupSnapshot;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use OpenTally\BagistoTallySync\Models\TallyLedger;
use OpenTally\BagistoTallySync\Models\TallyOutstandingBill;
use OpenTally\BagistoTallySync\Models\TallyWriteAuditLog;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

// ============================================================================
// Hub 6 Parties 360, Ageing With On Account Residual, Notes, And Reminders
// ============================================================================

it('renders parties 360, statement pdf, notes, custom-slab ageing, and auto-reminder rules crud', function () {
    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $company->id,
    ])->assertOk();

    $ledger = TallyLedger::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'led-party-001',
        'name' => 'Apex Architectural Supplies',
        'parent_group' => 'Sundry Debtors',
        'primary_group' => 'sundry_debtors',
        'mobile' => '9829098290',
        'email' => 'accounts@apex.example',
        'closing_balance' => '-15000.00',
    ]);

    TallyOutstandingBill::create([
        'tally_company_id' => $company->id,
        'bill_key_hash' => hash('sha256', 'led-party-001|receivable|INV-900|2026-04-01|0'),
        'ledger_guid' => 'led-party-001',
        'party_name' => 'Apex Architectural Supplies',
        'bill_name' => 'INV-900',
        'bill_date' => '2026-04-01',
        'due_date' => '2026-05-01',
        'bill_type' => 'receivable',
        'opening_amount' => '-12000.00',
        'pending_amount' => '-12000.00',
        'is_debit' => true,
        'snapshot_batch_id' => 'batch-1',
    ]);

    $this->getJson(
        route('admin.tally_sync.parties.index', ['company_id' => $company->id]),
        ['X-Requested-With' => 'XMLHttpRequest']
    )
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    $this->get(route('admin.tally_sync.parties.view', $ledger->id))
        ->assertOk()
        ->assertSee('Apex Architectural Supplies');

    $statementPdf = $this->get(route('admin.tally_sync.parties.statement', [
        'ledgerId' => $ledger->id,
        'mode' => 'detailed',
    ]));

    $statementPdf->assertOk();
    expect(str_starts_with((string) $statementPdf->getContent(), '%PDF-'))->toBeTrue();

    $this->postJson(route('admin.tally_sync.parties.notes.store', $ledger->id), [
        'note_type' => 'promise_to_pay',
        'body' => 'Promised NEFT on Friday',
        'next_followup_date' => '2026-07-15',
    ])->assertStatus(201);

    $this->postJson(route('admin.tally_sync.parties.favourite', $ledger->id))
        ->assertOk()
        ->assertJsonPath('is_favourite', true);

    $this->get(route('admin.tally_sync.receivables.index', ['bill_type' => 'receivable']))
        ->assertOk()
        ->assertSee('Apex Architectural Supplies')
        ->assertSee('3,000.00');

    $this->getJson(
        route('admin.tally_sync.receivables.index', ['company_id' => $company->id, 'bill_type' => 'receivable']),
        ['X-Requested-With' => 'XMLHttpRequest']
    )
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    $this->postJson(route('admin.tally_sync.reminders.send'), [
        'company_id' => $company->id,
        'ledger_guids' => ['led-party-001'],
        'channel' => 'whatsapp_wa_me',
        'locale' => 'hi_Latn',
    ])->assertOk()
        ->assertJsonPath('count', 1);

    $ruleResp = $this->postJson(route('admin.tally_sync.reminders.rules.store'), [
        'company_id' => $company->id,
        'name' => 'Weekly Overdue Followup',
        'scope_type' => 'all_debtors',
        'channel' => 'whatsapp_cloud',
        'cadence' => 'weekly',
        'offset_days' => 7,
        'send_time_ist' => '10:30',
        'min_overdue_amount' => 1000,
        'template_locale' => 'hi_Latn',
        'auto_stop_on_paid' => true,
        'is_enabled' => true,
    ])->assertStatus(201);

    $ruleId = (int) $ruleResp->json('rule.id');

    $this->putJson(route('admin.tally_sync.reminders.rules.update', $ruleId), [
        'company_id' => $company->id,
        'name' => 'Weekly Overdue Updated',
        'scope_type' => 'all_debtors',
        'channel' => 'email',
        'cadence' => 'weekly',
        'is_enabled' => false,
    ])->assertOk();

    $this->deleteJson(route('admin.tally_sync.reminders.rules.destroy', $ruleId))
        ->assertOk()
        ->assertJsonPath('deleted', true);
});

// ============================================================================
// Hub 7 Cloud Backups, Encrypted Audit Logs XML Gate, And Multi-User Team RBAC
// ============================================================================

it('manages cloud backups, enforces super-admin xml decrypt gate, and verifies owner vs ungranted custom rbac', function () {
    Storage::fake('private');

    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $company->id,
    ])->assertOk();

    $uuid = '99999999-aaaa-bbbb-cccc-dddddddddddd';

    Storage::disk('private')->put("tally-backups/{$uuid}.otbak", 'encrypted-otbak-payload');

    TallyBackupSnapshot::create([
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
        'encrypted_bytes' => 23,
        'company_folder_number' => '100001',
        'key_fingerprint' => '1234567890abcdef',
        'ciphertext_sha256' => hash('sha256', 'encrypted-otbak-payload'),
        'verified_at' => now(),
    ]);

    $auditLog = TallyWriteAuditLog::create([
        'tally_company_id' => $company->id,
        'action_type' => 'sales',
        'posting_mode' => 'optional',
        'remote_id' => 'ot-audit-001',
        'tally_guid' => 'guid-audit-001',
        'request_sha256' => hash('sha256', '<ENVELOPE>SECRET</ENVELOPE>'),
        'request_xml_encrypted' => Crypt::encryptString('<ENVELOPE>SECRET</ENVELOPE>'),
        'response_xml_encrypted' => Crypt::encryptString('<RESPONSE><CREATED>1</CREATED></RESPONSE>'),
        'readback_verdict' => 'confirmed',
        'created_at' => now(),
    ]);

    $this->get(route('admin.tally_sync.backups.index'))
        ->assertOk()
        ->assertSee("http://127.0.0.1:19450/restore?backup_uuid={$uuid}", false);

    $this->getJson(
        route('admin.tally_sync.backups.index', ['company_id' => $company->id]),
        ['X-Requested-With' => 'XMLHttpRequest']
    )
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    $this->postJson(route('admin.tally_sync.backups.trigger'), ['company_id' => $company->id])
        ->assertOk()
        ->assertJsonPath('backup_requested', true);

    $this->postJson(route('admin.tally_sync.backups.pin', $uuid), [
        'is_pinned' => true,
        'pin_label' => 'FY26 Audit Close',
    ])->assertOk()
        ->assertJsonPath('retention_tier', 'pinned');

    $this->postJson(route('admin.tally_sync.backups.share', $uuid), [
        'recipient_email' => 'auditor@firm.example',
        'ttl_hours' => 12,
    ])->assertStatus(201)
        ->assertJsonPath('is_encrypted', true);

    $this->get(route('admin.tally_sync.backups.download', $uuid))->assertOk();

    $cardPdf = $this->get(route('admin.tally_sync.backups.recovery_card'));
    $cardPdf->assertOk();
    expect(str_starts_with((string) $cardPdf->getContent(), '%PDF-'))->toBeTrue();

    $this->getJson(
        route('admin.tally_sync.audit_logs.index', ['company_id' => $company->id]),
        ['X-Requested-With' => 'XMLHttpRequest']
    )
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    $this->getJson(route('admin.tally_sync.audit_logs.xml', $auditLog->id))
        ->assertOk()
        ->assertJsonPath('request_xml', '<ENVELOPE>SECRET</ENVELOPE>');

    $staffRole = Role::factory()->create([
        'permission_type' => 'custom',
        'permissions' => [
            'tally_sync',
            'tally_sync.dashboard',
            'tally_sync.backups',
            'tally_sync.audit_logs',
            'tally_sync.team_access',
        ],
    ]);

    $ownerStaff = Admin::factory()->create(['role_id' => $staffRole->id, 'status' => 1]);
    $ungrantedStaff = Admin::factory()->create(['role_id' => $staffRole->id, 'status' => 1]);

    $this->actingAs($superAdmin, 'admin')
        ->postJson(route('admin.tally_sync.team_access.update'), [
            'company_id' => $company->id,
            'admin_id' => $ownerStaff->id,
            'role_preset' => 'owner',
        ])->assertOk()
        ->assertJsonPath('access.role_preset', 'owner')
        ->assertJsonPath('access.can_manage_backups', true);

    $this->actingAs($ownerStaff, 'admin')
        ->get(route('admin.tally_sync.dashboard.index'))
        ->assertOk();

    $this->actingAs($ownerStaff, 'admin')
        ->getJson(route('admin.tally_sync.audit_logs.xml', $auditLog->id))
        ->assertStatus(403);

    $this->actingAs($ungrantedStaff, 'admin')
        ->get(route('admin.tally_sync.dashboard.index'))
        ->assertStatus(403);

    $this->actingAs($ungrantedStaff, 'admin')
        ->get(route('admin.tally_sync.backups.index'))
        ->assertStatus(403);

    $accessRow = TallyCompanyUserAccess::where('tally_company_id', $company->id)
        ->where('admin_id', $ownerStaff->id)
        ->firstOrFail();

    $this->actingAs($superAdmin, 'admin')
        ->deleteJson(route('admin.tally_sync.team_access.destroy', $accessRow->id))
        ->assertOk()
        ->assertJsonPath('deleted', true);
});
