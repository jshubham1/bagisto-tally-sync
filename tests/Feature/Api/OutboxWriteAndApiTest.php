<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use OpenTally\BagistoTallySync\Events\TallyOutboxAcknowledged;
use OpenTally\BagistoTallySync\Exceptions\OutboxValidationException;
use OpenTally\BagistoTallySync\Models\TallyAgent;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use OpenTally\BagistoTallySync\Models\TallyOutboxJob;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use OpenTally\BagistoTallySync\Models\TallyWriteAuditLog;
use OpenTally\BagistoTallySync\Services\OutboxWriteService;
use OpenTally\BagistoTallySync\Services\QuotationService;
use OpenTally\BagistoTallySync\Support\GstValidator;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

beforeEach(function () {
    Cache::flush();
});

// ============================================================================
// Anti-Corruption Shield Pre-Flight Validation Rules
// ============================================================================

it('enforces zero-sum paise, GST state rules, GSTIN checksum, date locks, auto-renumber, edu mode, and zero delete', function () {
    $paired = $this->pairTestAgent();

    $validRjGstin = '08AABCU9603R1Z'.GstValidator::computeChecksum('08AABCU9603R1Z');

    $validDlGstin = '07AAACR5055K1Z'.GstValidator::computeChecksum('07AAACR5055K1Z');

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'gstin' => $validRjGstin,
        'state_name' => 'Rajasthan',
        'books_from' => '2026-04-01',
        'ending_at' => '2027-03-31',
        'last_voucher_date' => '2026-06-15',
    ]);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $company->update([
        'min_writable_date' => '2026-05-01',
        'voucher_numbering_json' => [
            [
                'name' => 'Sales',
                'parent' => 'sales',
                'numbering_method' => 'Automatic',
                'numbering_behavior' => 'Renumber Vouchers',
            ],
        ],
    ]);

    $service = app(OutboxWriteService::class);

    $balancedIntraPayload = [
        'voucher_type' => 'Sales',
        'voucher_date' => '2026-06-20',
        'party_name' => 'Jaipur Hardware',
        'party_gstin' => $validRjGstin,
        'place_of_supply' => 'Rajasthan',
        'ledger_entries' => [
            ['ledger_name' => 'Jaipur Hardware', 'is_party_ledger' => true, 'is_debit' => true, 'signed_amount_paise' => -118000],
            ['ledger_name' => 'Sales GST', 'is_debit' => false, 'signed_amount_paise' => 100000],
            ['ledger_name' => 'Output CGST 9%', 'is_debit' => false, 'tax_type' => 'cgst', 'signed_amount_paise' => 9000],
            ['ledger_name' => 'Output SGST 9%', 'is_debit' => false, 'tax_type' => 'sgst', 'signed_amount_paise' => 9000],
        ],
    ];

    $preview = $service->previewAccountingImpact($company, 'sales', $balancedIntraPayload);

    expect($preview['is_balanced'])->toBeTrue()
        ->and($preview['posting_mode'])->toBe('optional')
        ->and($preview['is_optional'])->toBeTrue()
        ->and($preview['gst_mode'])->toBe('intra_state')
        ->and($preview['total_debit_paise'])->toBe(118000)
        ->and($preview['total_credit_paise'])->toBe(118000);

    $unbalanced = $balancedIntraPayload;
    $unbalanced['ledger_entries'][0]['signed_amount_paise'] = -117999;

    expect(fn () => $service->enqueue($company, 'sales', $unbalanced))
        ->toThrow(OutboxValidationException::class, trans('tally_sync::app.safety.zero-sum-failed'));

    $deleteAttempt = $balancedIntraPayload;
    $deleteAttempt['tally_action'] = 'Delete';

    expect(fn () => $service->enqueue($company, 'sales', $deleteAttempt))
        ->toThrow(OutboxValidationException::class);

    $badGstin = $balancedIntraPayload;
    $badGstin['party_gstin'] = '08AABCU9603R1Z0';

    expect(fn () => $service->enqueue($company, 'sales', $badGstin))
        ->toThrow(OutboxValidationException::class);

    $intraWithIgst = [
        'voucher_type' => 'Sales',
        'voucher_date' => '2026-06-20',
        'party_gstin' => $validRjGstin,
        'place_of_supply' => 'Rajasthan',
        'ledger_entries' => [
            ['ledger_name' => 'Jaipur Hardware', 'is_debit' => true, 'signed_amount_paise' => -118000],
            ['ledger_name' => 'Sales GST', 'is_debit' => false, 'signed_amount_paise' => 100000],
            ['ledger_name' => 'Output IGST 18%', 'is_debit' => false, 'tax_type' => 'igst', 'signed_amount_paise' => 18000],
        ],
    ];

    expect(fn () => $service->enqueue($company, 'sales', $intraWithIgst))
        ->toThrow(OutboxValidationException::class);

    $interWithCgst = $balancedIntraPayload;
    $interWithCgst['party_gstin'] = $validDlGstin;
    $interWithCgst['place_of_supply'] = 'Delhi';

    expect(fn () => $service->enqueue($company, 'sales', $interWithCgst))
        ->toThrow(OutboxValidationException::class);

    $lockedPeriod = $balancedIntraPayload;
    $lockedPeriod['voucher_date'] = '2026-04-20';

    expect(fn () => $service->enqueue($company, 'sales', $lockedPeriod))
        ->toThrow(OutboxValidationException::class);

    $backdatedRegular = $balancedIntraPayload;
    $backdatedRegular['voucher_date'] = '2026-06-10';
    $backdatedRegular['posting_mode'] = 'regular';

    expect(fn () => $service->enqueue($company, 'sales', $backdatedRegular))
        ->toThrow(OutboxValidationException::class, trans('tally_sync::app.safety.auto-renumber-blocked'));

    $quotationJob = $service->enqueue($company, 'quotation', array_merge($balancedIntraPayload, [
        'posting_mode' => 'regular',
    ]));

    expect($quotationJob->posting_mode)->toBe('optional')
        ->and($quotationJob->payload_json['is_optional'])->toBeTrue();

    $agent = TallyAgent::findOrFail($paired['agent_id']);
    $agent->update(['is_educational_mode' => true]);
    $company->refresh();

    expect(fn () => $service->enqueue($company, 'sales', $balancedIntraPayload))
        ->toThrow(OutboxValidationException::class, trans('tally_sync::app.safety.educational-blocked'));

    $company->update(['is_sandbox' => true]);
    $company->refresh();

    $sandboxJob = $service->enqueue($company, 'sales', $balancedIntraPayload);

    expect($sandboxJob->status)->toBe('pending')
        ->and($sandboxJob->posting_mode)->toBe('optional');
});

// ============================================================================
// Maker-Checker Threshold And Anti-Self-Approval Guard
// ============================================================================

it('routes high-value entries to awaiting_approval and blocks non-owner self-approval', function () {
    $paired = $this->pairTestAgent();

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $company->update([
        'write_policy_json' => [
            'default_posting_mode' => 'optional',
            'require_two_step_approval_above_paise' => 50000,
        ],
    ]);

    $customRole = Role::factory()->create([
        'permission_type' => 'custom',
        'permissions' => ['tally_sync', 'tally_sync.vouchers', 'tally_sync.vouchers_approve'],
    ]);

    $makerStaff = Admin::factory()->create(['role_id' => $customRole->id, 'status' => 1]);

    $checkerStaff = Admin::factory()->create(['role_id' => $customRole->id, 'status' => 1]);

    TallyCompanyUserAccess::create([
        'tally_company_id' => $company->id,
        'admin_id' => $makerStaff->id,
        'role_preset' => 'accountant',
        'can_approve_vouchers' => true,
    ]);

    TallyCompanyUserAccess::create([
        'tally_company_id' => $company->id,
        'admin_id' => $checkerStaff->id,
        'role_preset' => 'accountant',
        'can_approve_vouchers' => true,
    ]);

    $service = app(OutboxWriteService::class);

    $job = $service->enqueue($company, 'sales', [
        'voucher_type' => 'Sales',
        'voucher_date' => '2026-06-20',
        'total_amount_paise' => 100000,
        'ledger_entries' => [
            ['ledger_name' => 'Party A', 'is_debit' => true, 'signed_amount_paise' => -100000],
            ['ledger_name' => 'Sales', 'is_debit' => false, 'signed_amount_paise' => 100000],
        ],
    ], (int) $makerStaff->id);

    expect($job->status)->toBe('awaiting_approval');

    expect(fn () => $service->approve($job, (int) $makerStaff->id))
        ->toThrow(OutboxValidationException::class, 'Makers cannot self-approve their own restricted vouchers.');

    $approved = $service->approve($job, (int) $checkerStaff->id);

    expect($approved->status)->toBe('pending')
        ->and((int) $approved->approved_by_admin_id)->toBe((int) $checkerStaff->id)
        ->and($approved->approved_at)->not->toBeNull();
});

// ============================================================================
// Wire API Outbox Lease, Expired-Lease Verifying Transition, Ack, And Audit Log
// ============================================================================

it('recovers expired leases strictly to verifying, enforces lease tokens, encrypts audit XML, and fires event', function () {
    Event::fake([TallyOutboxAcknowledged::class]);

    $paired = $this->pairTestAgent();

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $service = app(OutboxWriteService::class);

    $freshJob = $service->enqueue($company, 'sales', [
        'voucher_type' => 'Sales',
        'voucher_date' => '2026-06-21',
        'ledger_entries' => [
            ['ledger_name' => 'Party X', 'is_debit' => true, 'signed_amount_paise' => -50000],
            ['ledger_name' => 'Sales', 'is_debit' => false, 'signed_amount_paise' => 50000],
        ],
    ]);

    $expiredJob = $service->enqueue($company, 'receipt', [
        'voucher_type' => 'Receipt',
        'voucher_date' => '2026-06-21',
        'ledger_entries' => [
            ['ledger_name' => 'Cash', 'is_debit' => true, 'signed_amount_paise' => -25000],
            ['ledger_name' => 'Party X', 'is_debit' => false, 'signed_amount_paise' => 25000],
        ],
    ]);

    $expiredJob->forceFill([
        'status' => 'leased',
        'lease_token' => 'stale-lease-token',
        'leased_by_agent_id' => $paired['agent_id'],
        'leased_until' => now()->subMinutes(5),
        'attempts' => 1,
    ])->save();

    $leaseResponse = $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/outbox/lease',
        [
            'tally_company_id' => $company->id,
            'limit' => 5,
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
    )->assertOk();

    $leasedJobs = $leaseResponse->json('jobs');

    expect($leasedJobs)->toHaveCount(2)
        ->and($leasedJobs[0]['job_id'])->toBe((int) $expiredJob->id)
        ->and($leasedJobs[0]['must_verify'])->toBeTrue()
        ->and($leasedJobs[1]['job_id'])->toBe((int) $freshJob->id)
        ->and($leasedJobs[1]['must_verify'])->toBeFalse();

    $this->sendSignedTallyRequest(
        'POST',
        "/api/tally-sync/v1/outbox/{$freshJob->id}/ack",
        [
            'lease_token' => 'wrong-token',
            'status' => 'confirmed',
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
    )->assertStatus(409)
        ->assertJsonPath('error', 'invalid_lease_token');

    $rawRequestXml = '<ENVELOPE><HEADER><TALLYREQUEST>Import Data</TALLYREQUEST></HEADER></ENVELOPE>';

    $rawResponseXml = '<RESPONSE><CREATED>1</CREATED><ERRORS>0</ERRORS><EXCEPTIONS>0</EXCEPTIONS></RESPONSE>';

    $this->sendSignedTallyRequest(
        'POST',
        "/api/tally-sync/v1/outbox/{$freshJob->id}/ack",
        [
            'lease_token' => $leasedJobs[1]['lease_token'],
            'status' => 'confirmed',
            'tally_guid' => 'tally-guid-confirmed-001',
            'tally_master_id' => '4512',
            'tally_voucher_number' => 'INV-2026-042',
            'counters' => ['created' => 1, 'altered' => 0, 'deleted' => 0, 'ignored' => 0, 'errors' => 0, 'cancelled' => 0, 'exceptions' => 0],
            'readback_verdict' => 'confirmed',
            'request_xml' => $rawRequestXml,
            'response_xml' => $rawResponseXml,
            'duration_ms' => 412,
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
    )->assertOk()
        ->assertJsonPath('status', 'confirmed');

    $freshJob->refresh();

    expect($freshJob->status)->toBe('confirmed')
        ->and($freshJob->tally_guid)->toBe('tally-guid-confirmed-001')
        ->and($freshJob->tally_master_id)->toBe(4512)
        ->and($freshJob->tally_voucher_number)->toBe('INV-2026-042');

    $auditLog = TallyWriteAuditLog::where('tally_outbox_job_id', $freshJob->id)->first();

    expect($auditLog)->not->toBeNull()
        ->and($auditLog->request_xml_encrypted)->not->toBe($rawRequestXml)
        ->and(Crypt::decryptString($auditLog->request_xml_encrypted))->toBe($rawRequestXml)
        ->and(Crypt::decryptString($auditLog->response_xml_encrypted))->toBe($rawResponseXml)
        ->and($auditLog->request_sha256)->toBe(hash('sha256', $rawRequestXml));

    Event::assertDispatched(TallyOutboxAcknowledged::class, function (TallyOutboxAcknowledged $event) use ($freshJob): bool {
        return $event->jobId === (int) $freshJob->id
            && $event->status === 'confirmed'
            && $event->tallyGuid === 'tally-guid-confirmed-001';
    });

    $syncedVoucher = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'tally-guid-confirmed-001',
        'remote_id' => $freshJob->remote_id,
        'voucher_type' => 'Sales',
        'voucher_type_parent' => 'sales',
        'voucher_number' => 'INV-2026-042',
        'voucher_date' => '2026-06-21',
        'party_name' => 'Party X',
        'total_amount' => '500.00',
    ]);

    $admin = $this->loginAsAdmin();

    $cancelJob = $service->enqueueCancel($company, $syncedVoucher, (int) $admin->id, true, 'Duplicate entry');

    expect($cancelJob->entity_type)->toBe('voucher_cancel')
        ->and($cancelJob->posting_mode)->toBe('cancel')
        ->and($cancelJob->payload_json['tally_action'])->toBe('Cancel')
        ->and($cancelJob->payload_json['original_request_xml'])->toBe($rawRequestXml);
});

// ============================================================================
// Quotations CRUD And One-Click Conversion To Sales Order Or Invoice
// ============================================================================

it('creates quotations and converts them in one click to validated Sales Order or Sales Invoice outbox jobs', function () {
    $paired = $this->pairTestAgent();

    $validRjGstin = '08AABCU9603R1Z'.GstValidator::computeChecksum('08AABCU9603R1Z');

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'gstin' => $validRjGstin,
        'state_name' => 'Rajasthan',
    ]);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $quotationService = app(QuotationService::class);

    $quote = $quotationService->create($company, [
        'quote_date' => '2026-06-22',
        'party_name' => 'Modern Interiors',
        'party_gstin' => $validRjGstin,
        'items' => [
            [
                'stock_item_name' => 'SS Mortise Handle',
                'hsn_code' => '83024110',
                'qty' => 10,
                'rate_paise' => 50000,
                'gst_rate' => 18,
            ],
        ],
    ]);

    expect($quote->status)->toBe('draft')
        ->and($quote->taxable_amount)->toBe('5000.00')
        ->and($quote->tax_amount)->toBe('900.00')
        ->and($quote->total_amount)->toBe('5900.00');

    $soJob = $quotationService->convertToSalesOrder($quote, [
        'place_of_supply' => 'Rajasthan',
    ]);

    $quote->refresh();

    expect($soJob)->toBeInstanceOf(TallyOutboxJob::class)
        ->and($soJob->entity_type)->toBe('sales_order')
        ->and($soJob->posting_mode)->toBe('optional')
        ->and($quote->status)->toBe('converted_so')
        ->and((int) $quote->converted_outbox_job_id)->toBe((int) $soJob->id);

    expect(fn () => $quotationService->convertToSalesInvoice($quote))
        ->toThrow(OutboxValidationException::class);

    $quote2 = $quotationService->create($company, [
        'quote_date' => '2026-06-23',
        'party_name' => 'City Builders',
        'items' => [
            ['stock_item_name' => 'Door Closer', 'qty' => 2, 'rate_paise' => 100000, 'gst_rate' => 18],
        ],
    ]);

    $invJob = $quotationService->convertToSalesInvoice($quote2, [
        'place_of_supply' => 'Rajasthan',
    ]);

    $quote2->refresh();

    expect($invJob->entity_type)->toBe('sales')
        ->and($quote2->status)->toBe('converted_inv');
});
