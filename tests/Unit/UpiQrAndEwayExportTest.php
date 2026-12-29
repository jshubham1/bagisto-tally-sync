<?php

use OpenTally\BagistoTallySync\Support\EwayJsonExporter;
use OpenTally\BagistoTallySync\Support\UpiQrBuilder;

// ============================================================================
// Dynamic NPCI UPI QR URI Builder
// ============================================================================

it('builds amount-locked NPCI UPI payment URIs and rejects invalid VPAs or non-positive amounts', function () {
    $uri = UpiQrBuilder::buildFromPaise(
        'merchant@icici',
        'Acme Hardware Traders',
        125075,
        'Invoice INV-101',
        'INV101',
    );

    expect($uri)->toStartWith('upi://pay?')
        ->and($uri)->toContain('pa=merchant%40icici')
        ->and($uri)->toContain('am=1250.75')
        ->and($uri)->toContain('cu=INR')
        ->and($uri)->toContain('tn=Invoice%20INV-101')
        ->and($uri)->toContain('tr=INV101');

    expect(fn () => UpiQrBuilder::buildFromPaise('invalid-vpa', 'Acme', 100))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => UpiQrBuilder::buildFromPaise('merchant@icici', 'Acme', 0))
        ->toThrow(InvalidArgumentException::class);
});

// ============================================================================
// NIC Offline E-Way Bill JSON Export
// ============================================================================

it('exports NIC offline e-Way Bill JSON splitting intra-state CGST+SGST and inter-state IGST', function () {
    $exporter = new EwayJsonExporter;

    $intraPayload = $exporter->export(
        [
            'voucher_number' => 'INV-2026-001',
            'voucher_date' => '2026-05-15',
            'party_name' => 'Jaipur Builders',
            'party_gstin' => '08AAACB5343E1Z5',
            'taxable_amount' => '10000.00',
            'tax_amount' => '1800.00',
            'total_amount' => '11800.00',
        ],
        [
            'name' => 'Acme Hardware',
            'gstin' => '08AABCU9603R1ZM',
        ],
        [
            [
                'stock_item_name' => 'SS Mortise Lock',
                'hsn_code' => '8301-40',
                'billed_qty' => 10,
                'unit' => 'pcs',
                'amount' => '10000.00',
                'gst_rate' => '18.00',
            ],
        ]
    );

    $bill = $intraPayload['billLists'][0];

    expect($intraPayload['version'])->toBe(EwayJsonExporter::SCHEMA_VERSION)
        ->and($bill['docDate'])->toBe('15/05/2026')
        ->and($bill['fromStateCode'])->toBe(8)
        ->and($bill['toStateCode'])->toBe(8)
        ->and($bill['cgstValue'])->toBe(900.0)
        ->and($bill['sgstValue'])->toBe(900.0)
        ->and($bill['igstValue'])->toBe(0)
        ->and($bill['itemList'][0]['hsnCode'])->toBe(830140)
        ->and($bill['itemList'][0]['cgstRate'])->toBe(9.0)
        ->and($bill['itemList'][0]['igstRate'])->toBe(0);

    $interJson = $exporter->exportJson(
        [
            'voucher_number' => 'INV-2026-002',
            'voucher_date' => '2026-05-16',
            'party_name' => 'Delhi Hardware Corp',
            'party_gstin' => '07AAACR5055K1Z1',
            'taxable_amount' => '10000.00',
            'tax_amount' => '1800.00',
            'total_amount' => '11800.00',
        ],
        [
            'name' => 'Acme Hardware',
            'gstin' => '08AABCU9603R1ZM',
        ],
        [
            [
                'stock_item_name' => 'Brass Hinge',
                'hsn_code' => '83024110',
                'billed_qty' => 20,
                'unit' => 'NOS',
                'amount' => '10000.00',
                'gst_rate' => '18.00',
            ],
        ]
    );

    $decoded = json_decode($interJson, true, 512, JSON_THROW_ON_ERROR);

    expect($decoded['billLists'][0]['igstValue'])->toBe(1800)
        ->and($decoded['billLists'][0]['cgstValue'])->toBe(0)
        ->and($decoded['billLists'][0]['itemList'][0]['igstRate'])->toBe(18);
});
