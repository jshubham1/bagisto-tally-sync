<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use OpenTally\BagistoTallySync\Models\TallyCompany;
use OpenTally\BagistoTallySync\Models\TallyLedger;
use OpenTally\BagistoTallySync\Models\TallyVoucher;
use OpenTally\BagistoTallySync\Models\TallyVoucherLedgerEntry;
use OpenTally\BagistoTallySync\Models\TallyVoucherLine;
use OpenTally\BagistoTallySync\Services\AnalyticsService;
use OpenTally\BagistoTallySync\Support\GstValidator;
use OpenTally\BagistoTallySync\Support\TallyLocale;

beforeEach(function () {
    Cache::flush();
    TallyLocale::reset();
    app()->setLocale('en');
});

// ============================================================================
// Master Name To GUID And GST Rate Resolution During Bridge Voucher Ingest
// ============================================================================

it('resolves ledger and stock item GUIDs plus GST rate on GST books while keeping Non-GST books and exempt vouchers at zero', function () {
    Queue::fake();

    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $rjGstin = '08AABCU9603R1Z'.GstValidator::computeChecksum('08AABCU9603R1Z');

    $gstRegistered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'company_guid' => 'gst-master-resolve-co',
        'company_number' => '100900',
        'name' => 'Apex Hardware GST Books',
        'gstin' => $rjGstin,
        'state_name' => 'Rajasthan',
        'book_mode' => 'gst',
    ]);

    $gstCompany = TallyCompany::findOrFail($gstRegistered['tally_company_id']);

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/masters',
        [
            'tally_company_id' => $gstCompany->id,
            'alter_id_to' => 100,
            'ledgers' => [
                [
                    'tally_guid' => 'led-party-gst-1',
                    'name' => 'Apex Hardware Traders',
                    'parent_group' => 'Sundry Debtors',
                    'primary_group' => 'sundry_debtors',
                    'gstin' => $rjGstin,
                    'opening_balance_paise' => 0,
                    'closing_balance_paise' => -1180000,
                ],
                [
                    'tally_guid' => 'led-sales-gst-1',
                    'name' => 'GST Sales 18%',
                    'parent_group' => 'Sales Accounts',
                    'primary_group' => 'sales',
                ],
                [
                    'tally_guid' => 'led-cgst-1',
                    'name' => 'Output CGST',
                    'parent_group' => 'Duties & Taxes',
                    'primary_group' => 'duties_taxes',
                ],
                [
                    'tally_guid' => 'led-sgst-1',
                    'name' => 'Output SGST',
                    'parent_group' => 'Duties & Taxes',
                    'primary_group' => 'duties_taxes',
                ],
            ],
            'stock_items' => [
                [
                    'tally_guid' => 'si-mortise-gst-1',
                    'name' => 'SS Mortise Handle 8 Inch',
                    'part_no' => 'MH-800',
                    'hsn_code' => '83024110',
                    'gst_rate' => 18.00,
                    'closing_qty' => 50,
                    'closing_value_paise' => 5000000,
                ],
            ],
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-mst-resolve-gst-'.bin2hex(random_bytes(4)),
    )->assertOk();

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/vouchers',
        [
            'tally_company_id' => $gstCompany->id,
            'alter_id_to' => 200,
            'vouchers' => [
                [
                    'tally_guid' => 'vch-bridge-taxable-1',
                    'master_id' => 5001,
                    'alter_id' => 200,
                    'voucher_type' => 'Sales',
                    'voucher_type_parent' => 'sales',
                    'voucher_number' => 'GST/26-27/001',
                    'voucher_date' => '2026-05-15',
                    'party_ledger_guid' => null,
                    'party_name' => '  apex hardware traders  ',
                    'party_gstin' => $rjGstin,
                    'place_of_supply' => 'Rajasthan',
                    'total_amount_paise' => 1180000,
                    'taxable_amount_paise' => 1000000,
                    'tax_amount_paise' => 180000,
                    'is_invoice' => true,
                    'lines' => [
                        [
                            'stock_item_guid' => null,
                            'stock_item_name' => 'ss mortise handle 8 inch',
                            'hsn_code' => null,
                            'unit' => 'NOS',
                            'billed_qty' => 10,
                            'rate' => 1000,
                            'gst_rate' => 0,
                            'amount_paise' => 1000000,
                        ],
                    ],
                    'ledger_entries' => [
                        [
                            'ledger_guid' => null,
                            'ledger_name' => 'Apex Hardware Traders',
                            'is_party_ledger' => true,
                            'is_debit' => true,
                            'signed_amount_paise' => -1180000,
                        ],
                        [
                            'ledger_guid' => null,
                            'ledger_name' => 'GST Sales 18%',
                            'is_debit' => false,
                            'signed_amount_paise' => 1000000,
                        ],
                        [
                            'ledger_guid' => null,
                            'ledger_name' => 'Output CGST',
                            'is_debit' => false,
                            'signed_amount_paise' => 90000,
                        ],
                        [
                            'ledger_guid' => null,
                            'ledger_name' => 'Output SGST',
                            'is_debit' => false,
                            'signed_amount_paise' => 90000,
                        ],
                    ],
                ],
                [
                    'tally_guid' => 'vch-bridge-exempt-2',
                    'master_id' => 5002,
                    'alter_id' => 201,
                    'voucher_type' => 'Sales',
                    'voucher_type_parent' => 'sales',
                    'voucher_number' => 'GST/26-27/002-EXEMPT',
                    'voucher_date' => '2026-05-16',
                    'party_ledger_guid' => null,
                    'party_name' => 'Apex Hardware Traders',
                    'total_amount_paise' => 200000,
                    'taxable_amount_paise' => 200000,
                    'tax_amount_paise' => 0,
                    'is_invoice' => true,
                    'lines' => [
                        [
                            'stock_item_guid' => null,
                            'stock_item_name' => 'SS Mortise Handle 8 Inch',
                            'hsn_code' => null,
                            'unit' => 'NOS',
                            'billed_qty' => 2,
                            'rate' => 1000,
                            'gst_rate' => 0,
                            'amount_paise' => 200000,
                        ],
                    ],
                    'ledger_entries' => [
                        [
                            'ledger_guid' => null,
                            'ledger_name' => 'Apex Hardware Traders',
                            'is_party_ledger' => true,
                            'is_debit' => true,
                            'signed_amount_paise' => -200000,
                        ],
                        [
                            'ledger_guid' => null,
                            'ledger_name' => 'GST Sales 18%',
                            'is_debit' => false,
                            'signed_amount_paise' => 200000,
                        ],
                    ],
                ],
            ],
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-vch-resolve-gst-'.bin2hex(random_bytes(4)),
    )->assertOk();

    $taxableVoucher = TallyVoucher::where('tally_company_id', $gstCompany->id)
        ->where('tally_guid', 'vch-bridge-taxable-1')
        ->firstOrFail();

    $exemptVoucher = TallyVoucher::where('tally_company_id', $gstCompany->id)
        ->where('tally_guid', 'vch-bridge-exempt-2')
        ->firstOrFail();

    expect($taxableVoucher->party_ledger_guid)->toBe('led-party-gst-1')
        ->and($exemptVoucher->party_ledger_guid)->toBe('led-party-gst-1');

    $taxableLine = $taxableVoucher->lines()->firstOrFail();
    $exemptLine = $exemptVoucher->lines()->firstOrFail();

    expect($taxableLine->stock_item_guid)->toBe('si-mortise-gst-1')
        ->and($taxableLine->hsn_code)->toBe('83024110')
        ->and($taxableLine->gst_rate)->toBe('18.00')
        ->and($exemptLine->stock_item_guid)->toBe('si-mortise-gst-1')
        ->and($exemptLine->hsn_code)->toBe('83024110')
        ->and($exemptLine->gst_rate)->toBe('0.00');

    expect($taxableVoucher->ledgerEntries()->whereNull('ledger_guid')->count())->toBe(0);

    $partyLedger = TallyLedger::where('tally_company_id', $gstCompany->id)
        ->where('tally_guid', 'led-party-gst-1')
        ->firstOrFail();

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $gstCompany->id,
    ])->assertOk();

    $partyJson = $this->getJson(route('admin.tally_sync.parties.view', [
        'ledgerId' => $partyLedger->id,
        'from' => '2026-04-01',
        'to' => '2027-03-31',
    ]))->assertOk();

    expect($partyJson->json('statement.entries'))->toHaveCount(2)
        ->and($partyJson->json('profile.recent_vouchers'))->toHaveCount(2);

    $statementPdf = $this->get(route('admin.tally_sync.parties.statement', [
        'ledgerId' => $partyLedger->id,
        'mode' => 'detailed',
        'from' => '2026-04-01',
        'to' => '2027-03-31',
    ]))->assertOk();

    expect(str_starts_with((string) $statementPdf->getContent(), '%PDF-'))->toBeTrue();

    $analytics = app(AnalyticsService::class);

    $topCustomers = $analytics->topCustomers($gstCompany->id, '2026-04-01', '2027-03-31');

    expect($topCustomers)->toHaveCount(1)
        ->and($topCustomers[0]['ledger_id'])->toBe((int) $partyLedger->id)
        ->and($topCustomers[0]['party_ledger_guid'])->toBe('led-party-gst-1');

    $gstSummary = $analytics->gstSummary($gstCompany->id, '2026-04-01', '2027-03-31');

    $taxedHsnRow = collect($gstSummary['hsn_summary'])->firstWhere('gst_rate', '18.00');
    $exemptHsnRow = collect($gstSummary['hsn_summary'])->firstWhere('gst_rate', '0.00');

    expect($taxedHsnRow)->not->toBeNull()
        ->and($taxedHsnRow['hsn_code'])->toBe('83024110')
        ->and($taxedHsnRow['estimated_tax_paise'])->toBe(180000)
        ->and($exemptHsnRow)->not->toBeNull()
        ->and($exemptHsnRow['estimated_tax_paise'])->toBe(0);

    $nonGstRegistered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'company_guid' => 'nongst-kaccha-resolve-co',
        'company_number' => '100901',
        'name' => 'Apex Hardware Kaccha Books',
        'gstin' => null,
        'state_name' => 'Rajasthan',
        'book_mode' => 'non_gst',
    ]);

    $nonGstCompany = TallyCompany::findOrFail($nonGstRegistered['tally_company_id']);

    expect($nonGstCompany->isNonGstBook())->toBeTrue();

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/masters',
        [
            'tally_company_id' => $nonGstCompany->id,
            'alter_id_to' => 100,
            'ledgers' => [
                [
                    'tally_guid' => 'led-kaccha-party-1',
                    'name' => 'Kaccha Retail Customer',
                    'parent_group' => 'Sundry Debtors',
                    'primary_group' => 'sundry_debtors',
                ],
                [
                    'tally_guid' => 'led-kaccha-sales-1',
                    'name' => 'Cash Sales',
                    'parent_group' => 'Sales Accounts',
                    'primary_group' => 'sales',
                ],
            ],
            'stock_items' => [
                [
                    'tally_guid' => 'si-kaccha-item-1',
                    'name' => 'Brass Tower Bolt 6in',
                    'hsn_code' => '8302',
                    'gst_rate' => 18.00,
                    'closing_qty' => 100,
                    'closing_value_paise' => 2000000,
                ],
            ],
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-mst-resolve-kaccha-'.bin2hex(random_bytes(4)),
    )->assertOk();

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/vouchers',
        [
            'tally_company_id' => $nonGstCompany->id,
            'alter_id_to' => 200,
            'vouchers' => [
                [
                    'tally_guid' => 'vch-kaccha-1',
                    'master_id' => 6001,
                    'alter_id' => 200,
                    'voucher_type' => 'Sales',
                    'voucher_type_parent' => 'sales',
                    'voucher_number' => 'CM/26-27/001',
                    'voucher_date' => '2026-05-18',
                    'party_ledger_guid' => null,
                    'party_name' => 'Kaccha Retail Customer',
                    'total_amount_paise' => 500000,
                    'taxable_amount_paise' => 500000,
                    'tax_amount_paise' => 90000,
                    'lines' => [
                        [
                            'stock_item_guid' => null,
                            'stock_item_name' => 'Brass Tower Bolt 6in',
                            'gst_rate' => 0,
                            'billed_qty' => 5,
                            'rate' => 1000,
                            'amount_paise' => 500000,
                        ],
                    ],
                    'ledger_entries' => [
                        [
                            'ledger_guid' => null,
                            'ledger_name' => 'Kaccha Retail Customer',
                            'is_party_ledger' => true,
                            'is_debit' => true,
                            'signed_amount_paise' => -500000,
                        ],
                        [
                            'ledger_guid' => null,
                            'ledger_name' => 'Cash Sales',
                            'is_debit' => false,
                            'signed_amount_paise' => 500000,
                        ],
                    ],
                ],
            ],
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-vch-resolve-kaccha-'.bin2hex(random_bytes(4)),
    )->assertOk();

    $kacchaVoucher = TallyVoucher::where('tally_company_id', $nonGstCompany->id)
        ->where('tally_guid', 'vch-kaccha-1')
        ->firstOrFail();

    $kacchaLine = $kacchaVoucher->lines()->firstOrFail();

    expect($kacchaVoucher->party_ledger_guid)->toBe('led-kaccha-party-1')
        ->and($kacchaLine->stock_item_guid)->toBe('si-kaccha-item-1')
        ->and($kacchaLine->gst_rate)->toBe('0.00');

    $kacchaGst = $analytics->gstSummary($nonGstCompany->id, '2026-04-01', '2027-03-31');

    expect($kacchaGst['hsn_summary'][0]['estimated_tax_paise'])->toBe(0);
});

// ============================================================================
// Defensive Null-GUID Fallback Matching In AnalyticsService
// ============================================================================

it('matches legacy null-GUID vouchers and entries by case-insensitive ledger name across statement, profile, and top parties', function () {
    $paired = $this->pairTestAgent();

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $ledger = TallyLedger::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'led-legacy-fallback-1',
        'name' => 'Legacy Builders Pvt Ltd',
        'parent_group' => 'Sundry Debtors',
        'primary_group' => 'sundry_debtors',
        'opening_balance' => '0.00',
        'closing_balance' => '-7500.00',
    ]);

    $voucher = TallyVoucher::create([
        'tally_company_id' => $company->id,
        'tally_guid' => 'vch-legacy-null-guid-1',
        'voucher_type' => 'Sales',
        'voucher_type_parent' => 'sales',
        'voucher_number' => 'LEG-001',
        'voucher_date' => '2026-06-10',
        'party_ledger_guid' => null,
        'party_name' => 'legacy builders pvt ltd',
        'total_amount' => '7500.00',
    ]);

    TallyVoucherLedgerEntry::create([
        'tally_company_id' => $company->id,
        'tally_voucher_id' => $voucher->id,
        'entry_index' => 0,
        'ledger_guid' => null,
        'ledger_name' => 'LEGACY BUILDERS PVT LTD',
        'is_party_ledger' => true,
        'is_debit' => true,
        'signed_amount' => '-7500.00',
    ]);

    $analytics = app(AnalyticsService::class);

    $statement = $analytics->buildLedgerStatementData($company, $ledger, '2026-04-01', '2027-03-31', 'detailed');

    expect($statement['entries'])->toHaveCount(1)
        ->and($statement['entries'][0]['voucher_number'])->toBe('LEG-001')
        ->and($statement['closing_balance_paise'])->toBe(-750000);

    $profile = $analytics->partyProfile360($company->id, $ledger->tally_guid, '2026-04-01', '2027-03-31');

    expect($profile['monthly_trend'])->toHaveCount(1)
        ->and($profile['recent_vouchers'])->toHaveCount(1);

    $topCustomers = $analytics->topCustomers($company->id, '2026-04-01', '2027-03-31');

    expect($topCustomers)->toHaveCount(1)
        ->and($topCustomers[0]['ledger_id'])->toBe((int) $ledger->id)
        ->and($topCustomers[0]['party_ledger_guid'])->toBe($ledger->tally_guid);
});

// ============================================================================
// Bulk WhereIn Delete And Chunked Insert Idempotency On Voucher Re-Ingest
// ============================================================================

it('replaces voucher lines and ledger entries via two bulk whereIn deletes with zero duplicates on re-ingest', function () {
    Queue::fake();

    $paired = $this->pairTestAgent();

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret']);

    $companyId = (int) $registered['tally_company_id'];

    $buildBatch = static function (int $count, bool $shrinkFirst = false): array {
        $vouchers = [];

        for ($i = 1; $i <= $count; $i++) {
            $lines = [
                [
                    'line_index' => 0,
                    'stock_item_name' => "Item {$i}A",
                    'billed_qty' => 2,
                    'rate' => 500,
                    'amount_paise' => 100000,
                ],
            ];

            if (! ($shrinkFirst && $i === 1)) {
                $lines[] = [
                    'line_index' => 1,
                    'stock_item_name' => "Item {$i}B",
                    'billed_qty' => 1,
                    'rate' => 500,
                    'amount_paise' => 50000,
                ];
            }

            $entries = [
                [
                    'entry_index' => 0,
                    'ledger_name' => "Party {$i}",
                    'is_party_ledger' => true,
                    'is_debit' => true,
                    'signed_amount_paise' => -150000,
                ],
                [
                    'entry_index' => 1,
                    'ledger_name' => 'Sales Account',
                    'is_debit' => false,
                    'signed_amount_paise' => 150000,
                ],
            ];

            if (! ($shrinkFirst && $i === 1)) {
                $entries[] = [
                    'entry_index' => 2,
                    'ledger_name' => 'Round Off',
                    'is_debit' => false,
                    'signed_amount_paise' => 0,
                ];
            }

            $vouchers[] = [
                'tally_guid' => sprintf('bulk-vch-%03d', $i),
                'master_id' => 7000 + $i,
                'alter_id' => 100 + $i,
                'voucher_type' => 'Sales',
                'voucher_type_parent' => 'sales',
                'voucher_number' => sprintf('BULK-%03d', $i),
                'voucher_date' => '2026-06-01',
                'party_name' => "Party {$i}",
                'total_amount_paise' => 150000,
                'taxable_amount_paise' => 150000,
                'tax_amount_paise' => 0,
                'lines' => $lines,
                'ledger_entries' => $entries,
            ];
        }

        return $vouchers;
    };

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/vouchers',
        [
            'tally_company_id' => $companyId,
            'alter_id_to' => 125,
            'vouchers' => $buildBatch(25, false),
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-bulk-1-'.bin2hex(random_bytes(4)),
    )->assertOk()
        ->assertJsonPath('rows_upserted', 25)
        ->assertJsonPath('rows_deleted', 0);

    expect(TallyVoucherLine::where('tally_company_id', $companyId)->count())->toBe(50)
        ->and(TallyVoucherLedgerEntry::where('tally_company_id', $companyId)->count())->toBe(75);

    $lineDeletes = 0;

    $entryDeletes = 0;

    DB::listen(static function ($query) use (&$lineDeletes, &$entryDeletes): void {
        $sql = strtolower($query->sql);

        if (str_starts_with(ltrim($sql), 'delete')) {
            if (str_contains($sql, 'tally_voucher_lines')) {
                $lineDeletes++;
            }

            if (str_contains($sql, 'tally_voucher_ledger_entries')) {
                $entryDeletes++;
            }
        }
    });

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/vouchers',
        [
            'tally_company_id' => $companyId,
            'alter_id_to' => 130,
            'vouchers' => $buildBatch(25, false),
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-bulk-2-'.bin2hex(random_bytes(4)),
    )->assertOk()
        ->assertJsonPath('rows_upserted', 25)
        ->assertJsonPath('rows_deleted', 0);

    expect($lineDeletes)->toBe(1)
        ->and($entryDeletes)->toBe(1)
        ->and(TallyVoucherLine::where('tally_company_id', $companyId)->count())->toBe(50)
        ->and(TallyVoucherLedgerEntry::where('tally_company_id', $companyId)->count())->toBe(75);

    $this->sendSignedTallyRequest(
        'POST',
        '/api/tally-sync/v1/ingest/vouchers',
        [
            'tally_company_id' => $companyId,
            'alter_id_to' => 135,
            'vouchers' => $buildBatch(25, true),
        ],
        $paired['device_token'],
        $paired['hmac_secret'],
        'idemp-bulk-3-'.bin2hex(random_bytes(4)),
    )->assertOk()
        ->assertJsonPath('rows_upserted', 25)
        ->assertJsonPath('rows_deleted', 2);

    expect(TallyVoucherLine::where('tally_company_id', $companyId)->count())->toBe(49)
        ->and(TallyVoucherLedgerEntry::where('tally_company_id', $companyId)->count())->toBe(74);
});

// ============================================================================
// Large Dataset HTML Capping On GST Summary, Day Book, And Receivables Matrix
// ============================================================================

it('caps inline HTML rows on gst_summary, day_book, and receivables while keeping totals and CSV exports 100 percent complete', function () {
    $superAdmin = $this->loginAsAdmin();

    $paired = $this->pairTestAgent((int) $superAdmin->id);

    $rjGstin = '08AABCU9603R1Z'.GstValidator::computeChecksum('08AABCU9603R1Z');

    $registered = $this->registerTestCompany($paired['device_token'], $paired['hmac_secret'], [
        'gstin' => $rjGstin,
        'state_name' => 'Rajasthan',
    ]);

    $company = TallyCompany::findOrFail($registered['tally_company_id']);

    $this->postJson(route('admin.tally_sync.preferences.company'), [
        'company_id' => $company->id,
    ])->assertOk();

    $now = now();

    $voucherRows = [];

    for ($i = 1; $i <= 130; $i++) {
        $date = sprintf('2026-%02d-%02d', 4 + intdiv($i - 1, 25), (($i - 1) % 25) + 1);

        $voucherRows[] = [
            'tally_company_id' => $company->id,
            'tally_guid' => sprintf('gst-out-%04d', $i),
            'voucher_type' => 'Sales',
            'voucher_type_parent' => 'sales',
            'voucher_number' => sprintf('S-%04d', $i),
            'voucher_date' => $date,
            'party_name' => "Customer {$i}",
            'party_gstin' => $rjGstin,
            'place_of_supply' => 'Rajasthan',
            'taxable_amount' => '1000.00',
            'tax_amount' => '180.00',
            'total_amount' => '1180.00',
            'is_invoice' => true,
            'is_cancelled' => false,
            'is_optional' => false,
            'is_post_dated' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    for ($i = 1; $i <= 120; $i++) {
        $date = sprintf('2026-%02d-%02d', 4 + intdiv($i - 1, 25), (($i - 1) % 25) + 1);

        $voucherRows[] = [
            'tally_company_id' => $company->id,
            'tally_guid' => sprintf('gst-in-%04d', $i),
            'voucher_type' => 'Purchase',
            'voucher_type_parent' => 'purchase',
            'voucher_number' => sprintf('P-%04d', $i),
            'voucher_date' => $date,
            'party_name' => "Supplier {$i}",
            'party_gstin' => $rjGstin,
            'place_of_supply' => 'Rajasthan',
            'taxable_amount' => '500.00',
            'tax_amount' => '90.00',
            'total_amount' => '590.00',
            'is_invoice' => true,
            'is_cancelled' => false,
            'is_optional' => false,
            'is_post_dated' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    DB::table('tally_vouchers')->insert($voucherRows);

    $ledgerRows = [];

    $billRows = [];

    for ($i = 1; $i <= 115; $i++) {
        $amountDecimal = number_format(-((116 - $i) * 100), 2, '.', '');

        $guid = sprintf('rec-led-%04d', $i);

        $ledgerRows[] = [
            'tally_company_id' => $company->id,
            'tally_guid' => $guid,
            'name' => sprintf('Debtor %03d', $i),
            'parent_group' => 'Sundry Debtors',
            'primary_group' => 'sundry_debtors',
            'opening_balance' => '0.00',
            'closing_balance' => $amountDecimal,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $billRows[] = [
            'tally_company_id' => $company->id,
            'bill_key_hash' => hash('sha256', "rec-bill-{$company->id}-{$i}"),
            'ledger_guid' => $guid,
            'party_name' => sprintf('Debtor %03d', $i),
            'bill_name' => sprintf('BILL-%04d', $i),
            'bill_date' => '2026-05-01',
            'due_date' => '2026-05-15',
            'bill_type' => 'receivable',
            'opening_amount' => $amountDecimal,
            'pending_amount' => $amountDecimal,
            'is_debit' => true,
            'snapshot_batch_id' => 'snap-cap-test',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    DB::table('tally_ledgers')->insert($ledgerRows);
    DB::table('tally_outstanding_bills')->insert($billRows);

    $gstHtml = $this->get(route('admin.tally_sync.reports.show', [
        'reportType' => 'gst_summary',
        'from' => '2026-04-01',
        'to' => '2027-03-31',
    ]))->assertOk()->getContent();

    expect($gstHtml)->toContain('Showing latest 100 of 130 invoices')
        ->and($gstHtml)->toContain('Showing latest 100 of 120 invoices')
        ->and($gstHtml)->toContain('S-0130')
        ->and($gstHtml)->not->toContain('S-0001')
        ->and($gstHtml)->toContain('P-0120')
        ->and($gstHtml)->not->toContain('P-0001')
        ->and($gstHtml)->toContain('23,400.00')
        ->and($gstHtml)->toContain('10,800.00')
        ->and($gstHtml)->toContain('12,600.00');

    $gstAllHtml = $this->get(route('admin.tally_sync.reports.show', [
        'reportType' => 'gst_summary',
        'from' => '2026-04-01',
        'to' => '2027-03-31',
        'all' => '1',
    ]))->assertOk()->getContent();

    expect($gstAllHtml)->toContain('S-0001')
        ->and($gstAllHtml)->toContain('S-0130');

    $gstr1Csv = trim((string) $this->get(route('admin.tally_sync.reports.export', [
        'reportType' => 'gst_summary',
        'format' => 'csv',
        'section' => 'gstr1',
        'from' => '2026-04-01',
        'to' => '2027-03-31',
    ]))->assertOk()->getContent());

    $gstr1Lines = preg_split('/\r\n|\r|\n/', $gstr1Csv);

    expect($gstr1Lines)->toHaveCount(131)
        ->and($gstr1Csv)->toContain('S-0001')
        ->and($gstr1Csv)->toContain('S-0130');

    $gstr2Csv = trim((string) $this->get(route('admin.tally_sync.reports.export', [
        'reportType' => 'gst_summary',
        'format' => 'csv',
        'section' => 'gstr2',
        'from' => '2026-04-01',
        'to' => '2027-03-31',
    ]))->assertOk()->getContent());

    $gstr2Lines = preg_split('/\r\n|\r|\n/', $gstr2Csv);

    expect($gstr2Lines)->toHaveCount(121)
        ->and($gstr2Csv)->toContain('P-0001')
        ->and($gstr2Csv)->toContain('P-0120');

    $gstJson = $this->get(route('admin.tally_sync.reports.export', [
        'reportType' => 'gst_summary',
        'format' => 'json',
        'from' => '2026-04-01',
        'to' => '2027-03-31',
    ]))->assertOk()->json();

    expect(count($gstJson['gstr1']['b2b']) + count($gstJson['gstr1']['b2c']))->toBe(130)
        ->and(count($gstJson['gstr2']['b2b']) + count($gstJson['gstr2']['b2c']))->toBe(120);

    $dayBookHtml = $this->get(route('admin.tally_sync.reports.show', [
        'reportType' => 'day_book',
        'from' => '2026-04-01',
        'to' => '2027-03-31',
    ]))->assertOk()->getContent();

    expect($dayBookHtml)->toContain('Showing latest 200 of 250 entries')
        ->and($dayBookHtml)->toContain('S-0130')
        ->and($dayBookHtml)->not->toContain('S-0001');

    $dayBookCsv = trim((string) $this->get(route('admin.tally_sync.reports.export', [
        'reportType' => 'day_book',
        'format' => 'csv',
        'from' => '2026-04-01',
        'to' => '2027-03-31',
    ]))->assertOk()->getContent());

    $dayBookLines = preg_split('/\r\n|\r|\n/', $dayBookCsv);

    expect($dayBookLines)->toHaveCount(251)
        ->and($dayBookCsv)->toContain('S-0001')
        ->and($dayBookCsv)->toContain('S-0130')
        ->and($dayBookCsv)->toContain('P-0001');

    $receivablesHtml = $this->get(route('admin.tally_sync.receivables.index', [
        'bill_type' => 'receivable',
        'as_of_date' => '2026-06-01',
    ]))->assertOk()->getContent();

    expect($receivablesHtml)->toContain('Ageing Matrix (115 Parties)')
        ->and($receivablesHtml)->toContain('Showing top 100 of 115 parties by outstanding balance')
        ->and($receivablesHtml)->toContain('Total (115 Parties)')
        ->and($receivablesHtml)->toContain('Debtor 001')
        ->and($receivablesHtml)->not->toContain('Debtor 115');

    $receivablesAllHtml = $this->get(route('admin.tally_sync.receivables.index', [
        'bill_type' => 'receivable',
        'as_of_date' => '2026-06-01',
        'all' => '1',
    ]))->assertOk()->getContent();

    expect($receivablesAllHtml)->toContain('Debtor 115');
});
