<?php

use Illuminate\Support\Facades\Crypt;
use OpenTally\BagistoTallySync\Contracts\TallyNotifierContract;
use OpenTally\BagistoTallySync\Models\TallyCommunicationLog;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyCompanyUserAccess;
use OpenTally\BagistoTallySync\Models\TallyOutboxJob;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use OpenTally\BagistoTallySync\Models\TallyVoucherLedgerEntry;
use OpenTally\BagistoTallySync\Models\TallyVoucherLine;
use OpenTally\BagistoTallySync\Models\TallyWriteAuditLog;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

// ============================================================================
// Hub 3 Voucher DataGrid, Branded PDFs, Thermal Slip, e-Way JSON, And Sharing
// ============================================================================

it('serves voucher datagrid, invoice pdfs across locales, thermal slip, nic eway json, and share logs', function () {
    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);
    $company->update([
        'settings_json' => ['upi_vpa' => 'merchant@okhdfcbank'],
    ]);

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $company->id,
    ])->assertOk();

    $voucher = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'vch-studio-001',
        'remote_id' => 'ot-1-sales-001',
        'voucher_type' => 'Sales',
        'voucher_type_parent' => 'sales',
        'voucher_number' => 'GST-26-001',
        'voucher_date' => '2026-06-15',
        'party_name' => 'Jaipur Hardware Mart',
        'party_gstin' => '08AABCU9603R1ZN',
        'place_of_supply' => 'Rajasthan',
        'taxable_amount' => '10000.00',
        'tax_amount' => '1800.00',
        'total_amount' => '11800.00',
        'is_invoice' => true,
    ]);

    TallyVoucherLine::create([
        'tally_company_id' => $company->id,
        'tally_voucher_id' => $voucher->id,
        'line_index' => 0,
        'stock_item_name' => 'SS Mortise Lock 8in',
        'hsn_code' => '8301',
        'unit' => 'NOS',
        'actual_qty' => '10.0000',
        'billed_qty' => '10.0000',
        'rate' => '1000.0000',
        'gst_rate' => '18.00',
        'amount' => '10000.00',
    ]);

    TallyVoucherLedgerEntry::create([
        'tally_company_id' => $company->id,
        'tally_voucher_id' => $voucher->id,
        'entry_index' => 0,
        'ledger_name' => 'Jaipur Hardware Mart',
        'is_party_ledger' => true,
        'is_debit' => true,
        'signed_amount' => '-11800.00',
    ]);

    $this->get(route('admin.tally_sync.vouchers.index'))
        ->assertOk()
        ->assertSee('Bills &amp; Vouchers', false);

    $this->getJson(
        route('admin.tally_sync.vouchers.index', ['company_id' => $company->id]),
        ['X-Requested-With' => 'XMLHttpRequest']
    )
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    $this->getJson(route('admin.tally_sync.vouchers.view', $voucher->id))
        ->assertOk()
        ->assertJsonPath('voucher.voucher_number', 'GST-26-001');

    foreach (['tally_classic', 'modern_gst', 'simple'] as $template) {
        $pdfResp = $this->get(route('admin.tally_sync.vouchers.pdf', [
            'id' => $voucher->id,
            'template' => $template,
            'locale' => 'hi_Latn',
        ]));

        $pdfResp->assertOk();
        expect(str_starts_with((string) $pdfResp->getContent(), '%PDF-'))->toBeTrue();
    }

    $hindiPdf = $this->get(route('admin.tally_sync.vouchers.pdf', [
        'id' => $voucher->id,
        'template' => 'tally_classic',
        'locale' => 'hi_IN',
    ]));

    $hindiPdf->assertOk();
    expect(str_starts_with((string) $hindiPdf->getContent(), '%PDF-'))->toBeTrue();

    $this->get(route('admin.tally_sync.vouchers.thermal', ['id' => $voucher->id, 'width' => 58]))
        ->assertOk()
        ->assertSee('GST-26-001');

    $this->get(route('admin.tally_sync.vouchers.eway_json', $voucher->id))
        ->assertOk()
        ->assertJsonPath('version', '1.0.04')
        ->assertJsonPath('billLists.0.docNo', 'GST-26-001');

    $this->postJson(route('admin.tally_sync.vouchers.share', $voucher->id), [
        'channel' => 'whatsapp_wa_me',
        'recipient' => '9829012345',
        'locale' => 'hi_Latn',
    ])->assertOk()
        ->assertJsonPath('status', 'clicked');

    $voucher->refresh();

    expect($voucher->share_count)->toBe(1)
        ->and($voucher->shared_at)->not->toBeNull();

    $this->postJson(route('admin.tally_sync.vouchers.share', $voucher->id), [
        'channel' => 'whatsapp_cloud',
        'recipient' => '9829012345',
        'locale' => 'hi_Latn',
    ])->assertOk();

    $spy = new stdClass;
    $spy->payload = null;

    $this->app->instance(TallyNotifierContract::class, new class($spy) implements TallyNotifierContract
    {
        /**
         * Create a spy notifier capturing the reminder payload.
         */
        public function __construct(
            protected stdClass $spy,
        ) {}

        /**
         * Capture reminder payload and return a mock sent result.
         */
        public function sendReminder(array $payload): array
        {
            $this->spy->payload = $payload;

            return [
                'sent' => true,
                'status' => 'sent',
                'channel' => 'whatsapp_cloud',
                'provider_ref' => 'wamid.test-share-001',
            ];
        }

        /**
         * Return a mock digest result.
         */
        public function sendDigest(array $payload): array
        {
            return ['sent' => false, 'channel' => 'null', 'provider_ref' => null];
        }

        /**
         * Return a mock alert result.
         */
        public function sendAlert(array $payload): array
        {
            return ['sent' => false, 'channel' => 'null', 'provider_ref' => null];
        }
    });

    $this->app->make('router')->getRoutes()->getByName('admin.tally_sync.vouchers.share')?->flushController();

    $this->postJson(route('admin.tally_sync.vouchers.share', $voucher->id), [
        'channel' => 'whatsapp_cloud',
        'recipient' => '9829012345',
        'locale' => 'en',
    ])->assertOk()
        ->assertJsonPath('status', 'sent');

    $voucher->refresh();

    expect($spy->payload)->toBeArray()
        ->and($spy->payload['company_id'])->toBe((int) $company->id)
        ->and($spy->payload['voucher_id'])->toBe((int) $voucher->id)
        ->and($spy->payload['recipient'])->toBe('9829012345')
        ->and($spy->payload['locale'])->toBe('en')
        ->and($spy->payload['channel'])->toBe('whatsapp_cloud')
        ->and($spy->payload['statement_url'])->toContain('/api/tally-sync/v1/public-pdf/voucher/'.$voucher->id)
        ->and($spy->payload['statement_url'])->toContain('signature=')
        ->and($voucher->share_count)->toBe(3)
        ->and(TallyCommunicationLog::where('reference_id', $voucher->id)->where('channel', 'whatsapp_cloud')->where('provider_ref', 'wamid.test-share-001')->exists())->toBeTrue();
});

// ============================================================================
// Voucher Composer Dry-Run Preview, Maker-Checker Anti-Self-Approval, Cancel, Quotations
// ============================================================================

it('validates dry-run preview, enforces maker-checker anti-self-approval, safe cancel, and quotation conversion', function () {
    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);
    $company->update([
        'write_policy_json' => array_merge(
            (array) config('tally-sync.default_write_policy', []),
            [
                'require_two_step_approval_above_paise' => 50000,
                'allow_cancel_external_vouchers' => true,
            ]
        ),
    ]);

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $company->id,
    ])->assertOk();

    $this->get(route('admin.tally_sync.vouchers.create'))
        ->assertOk();

    $balancedPayload = [
        'company_id' => $company->id,
        'entity_type' => 'sales',
        'voucher_date' => '2026-07-01',
        'party_name' => 'Royal Fittings',
        'party_gstin' => '08AABCU9603R1ZN',
        'place_of_supply' => 'Rajasthan',
        'ledger_entries' => [
            ['ledger_name' => 'Royal Fittings', 'is_party_ledger' => true, 'is_debit' => true, 'signed_amount_paise' => -118000],
            ['ledger_name' => 'Sales GST', 'is_debit' => false, 'signed_amount_paise' => 100000],
            ['ledger_name' => 'Output CGST', 'is_debit' => false, 'tax_type' => 'cgst', 'signed_amount_paise' => 9000],
            ['ledger_name' => 'Output SGST', 'is_debit' => false, 'tax_type' => 'sgst', 'signed_amount_paise' => 9000],
        ],
    ];

    $this->postJson(route('admin.tally_sync.vouchers.preview'), $balancedPayload)
        ->assertOk()
        ->assertJsonPath('preview.is_balanced', true)
        ->assertJsonPath('preview.posting_mode', 'optional')
        ->assertJsonPath('preview.gst_mode', 'intra_state');

    $unbalanced = $balancedPayload;
    $unbalanced['ledger_entries'][0]['signed_amount_paise'] = -99900;

    $this->postJson(route('admin.tally_sync.vouchers.preview'), $unbalanced)
        ->assertStatus(422)
        ->assertJsonPath('error', 'zero_sum_failed');

    $quotationPayload = $balancedPayload;
    $quotationPayload['entity_type'] = 'quotation';

    $this->postJson(route('admin.tally_sync.vouchers.preview'), $quotationPayload)
        ->assertOk()
        ->assertJsonPath('payload.voucher_type', 'Sales Order')
        ->assertJsonPath('preview.posting_mode', 'optional');

    $customQuotationPayload = $quotationPayload;
    $customQuotationPayload['voucher_type'] = 'Custom Proforma';

    $this->postJson(route('admin.tally_sync.vouchers.preview'), $customQuotationPayload)
        ->assertOk()
        ->assertJsonPath('payload.voucher_type', 'Custom Proforma');

    $staffRole = Role::factory()->create([
        'permission_type' => 'custom',
        'permissions' => [
            'tally_sync',
            'tally_sync.vouchers',
            'tally_sync.vouchers.create',
            'tally_sync.vouchers.approve',
            'tally_sync.vouchers.cancel',
            'tally_sync.cancel_external',
            'tally_sync.quotations',
        ],
    ]);

    $makerStaff = Admin::factory()->create(['role_id' => $staffRole->id, 'status' => 1]);
    $checkerStaff = Admin::factory()->create(['role_id' => $staffRole->id, 'status' => 1]);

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

    $createdJobResp = $this->actingAs($makerStaff, 'admin')
        ->postJson(route('admin.tally_sync.vouchers.store'), $balancedPayload)
        ->assertStatus(201)
        ->assertJsonPath('status', 'awaiting_approval');

    $jobId = (int) $createdJobResp->json('job_id');

    $this->actingAs($makerStaff, 'admin')
        ->postJson(route('admin.tally_sync.approvals.approve', ['jobId' => $jobId, 'company_id' => $company->id]))
        ->assertStatus(403)
        ->assertJsonPath('error', 'self_approval_forbidden');

    $this->actingAs($checkerStaff, 'admin')
        ->postJson(route('admin.tally_sync.approvals.approve', ['jobId' => $jobId, 'company_id' => $company->id]))
        ->assertOk()
        ->assertJsonPath('status', 'pending');

    $this->actingAs($superAdmin, 'admin')
        ->getJson(
            route('admin.tally_sync.approvals.index', ['company_id' => $company->id]),
            ['X-Requested-With' => 'XMLHttpRequest']
        )
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    $externalVoucher = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'ext-vch-guid-1',
        'voucher_type' => 'Sales',
        'voucher_type_parent' => 'sales',
        'voucher_number' => 'EXT-001',
        'voucher_date' => '2026-07-02',
        'party_name' => 'Walk-in Buyer',
        'total_amount' => '2500.00',
    ]);

    $this->actingAs($makerStaff, 'admin')
        ->postJson(route('admin.tally_sync.vouchers.cancel_external', ['id' => $externalVoucher->id, 'company_id' => $company->id]))
        ->assertStatus(403);

    $this->actingAs($superAdmin, 'admin')
        ->postJson(route('admin.tally_sync.vouchers.cancel_external', ['id' => $externalVoucher->id, 'company_id' => $company->id]), [
            'reason' => 'Duplicate entry',
        ])
        ->assertStatus(201);

    $ownVoucher = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'own-vch-guid-1',
        'remote_id' => 'ot-own-1',
        'voucher_type' => 'Sales',
        'voucher_type_parent' => 'sales',
        'voucher_number' => 'OWN-001',
        'voucher_date' => '2026-07-02',
        'party_name' => 'Own Party',
        'total_amount' => '1000.00',
    ]);

    TallyWriteAuditLog::create([
        'tally_company_id' => $company->id,
        'action_type' => 'sales',
        'posting_mode' => 'optional',
        'remote_id' => 'ot-own-1',
        'tally_guid' => 'own-vch-guid-1',
        'request_sha256' => hash('sha256', '<ENVELOPE/>'),
        'request_xml_encrypted' => Crypt::encryptString('<ENVELOPE><VOUCHER/></ENVELOPE>'),
        'readback_verdict' => 'confirmed',
        'created_at' => now(),
    ]);

    $this->actingAs($makerStaff, 'admin')
        ->postJson(route('admin.tally_sync.vouchers.cancel', ['id' => $ownVoucher->id, 'company_id' => $company->id]), [
            'reason' => 'Buyer revised order',
        ])
        ->assertStatus(201);

    $quoteResp = $this->actingAs($superAdmin, 'admin')
        ->postJson(route('admin.tally_sync.quotations.store'), [
            'company_id' => $company->id,
            'party_name' => 'Design Studio',
            'quote_date' => '2026-07-05',
            'items' => [
                ['stock_item_name' => 'Concealed Hinge', 'qty' => 20, 'rate' => 250, 'gst_rate' => 18],
            ],
        ])->assertStatus(201);

    $quoteId = (int) $quoteResp->json('quotation.id');

    $this->actingAs($superAdmin, 'admin')
        ->getJson(
            route('admin.tally_sync.quotations.index', ['company_id' => $company->id]),
            ['X-Requested-With' => 'XMLHttpRequest']
        )
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    $this->actingAs($superAdmin, 'admin')
        ->postJson(route('admin.tally_sync.quotations.convert', $quoteId), [
            'target' => 'sales_order',
            'voucher_date' => '2026-07-05',
        ])->assertStatus(201)
        ->assertJsonPath('entity_type', 'sales_order');

    expect(TallyOutboxJob::where('source_type', 'tally_quotation')->where('source_id', $quoteId)->exists())->toBeTrue();
});
