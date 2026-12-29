<?php

use OpenTally\BagistoTallySync\Support\DefaultGstRateFormatter;
use OpenTally\BagistoTallySync\Support\EwayJsonExporter;
use OpenTally\BagistoTallySync\Support\PaiseFormatter;
use OpenTally\BagistoTallySync\Support\UpiQrBuilder;

// ============================================================================
// Pure-PHP Paise To Decimal Formatting
// ============================================================================

it('formats integer paise to exact two-decimal sql strings without bcmath', function (int $paise, string $expected) {
    expect(PaiseFormatter::toDecimal($paise))->toBe($expected);
})->with([
    'zero' => [0, '0.00'],
    'one paise' => [1, '0.01'],
    'negative one paise' => [-1, '-0.01'],
    'ninety nine paise' => [99, '0.99'],
    'one rupee' => [100, '1.00'],
    'positive amount' => [123456, '1234.56'],
    'negative amount' => [-123456, '-1234.56'],
    'php int max' => [PHP_INT_MAX, '92233720368547758.07'],
    'php int min' => [PHP_INT_MIN, '-92233720368547758.08'],
]);

// ============================================================================
// Decimal Parsing And Overflow Guards
// ============================================================================

it('parses decimal currency strings back into exact integer paise including int boundaries', function () {
    expect(PaiseFormatter::fromDecimal('0'))->toBe(0)
        ->and(PaiseFormatter::fromDecimal('1,23,456.78'))->toBe(12345678)
        ->and(PaiseFormatter::fromDecimal('-45.5'))->toBe(-4550)
        ->and(PaiseFormatter::fromDecimal('10.005'))->toBe(1001)
        ->and(PaiseFormatter::fromDecimal('-10.005'))->toBe(-1001)
        ->and(PaiseFormatter::fromDecimal('92233720368547758.07'))->toBe(PHP_INT_MAX)
        ->and(PaiseFormatter::fromDecimal('-92233720368547758.08'))->toBe(PHP_INT_MIN);
});

it('rejects malformed or overflowing decimal strings', function () {
    expect(fn () => PaiseFormatter::fromDecimal('not-a-number'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => PaiseFormatter::fromDecimal('92233720368547758.08'))
        ->toThrow(OverflowException::class)
        ->and(fn () => PaiseFormatter::fromDecimal('-92233720368547758.09'))
        ->toThrow(OverflowException::class);
});

// ============================================================================
// Indian Numbering System Grouping
// ============================================================================

it('formats paise using Indian lakh and crore grouping', function () {
    expect(PaiseFormatter::formatInr(1234567890))->toBe('₹1,23,45,678.90')
        ->and(PaiseFormatter::formatInr(-500000, true))->toBe('-₹5,000.00')
        ->and(PaiseFormatter::formatInr(99950, false))->toBe('999.50')
        ->and(PaiseFormatter::formatInr(PHP_INT_MIN))->toBe('-₹92,23,37,20,36,85,47,758.08');
});

// ============================================================================
// Supporting Utilities
// ============================================================================

it('builds valid npci upi payment uris and nic e-way bill json payloads', function () {
    $uri = UpiQrBuilder::buildFromPaise('merchant@icici', 'Acme Traders', 250050, 'Inv INV-01', 'INV01');

    expect($uri)->toStartWith('upi://pay?')
        ->toContain('pa=merchant%40icici')
        ->toContain('am=2500.50')
        ->toContain('cu=INR');

    $exporter = new EwayJsonExporter;

    $eway = $exporter->export(
        [
            'voucher_number' => 'INV-2026-001',
            'voucher_date' => '2026-05-10',
            'party_name' => 'Buyer Co',
            'party_gstin' => '07AABCU9603R1ZN',
            'taxable_amount' => 10000.00,
            'tax_amount' => 1800.00,
            'total_amount' => 11800.00,
        ],
        [
            'name' => 'Seller Co',
            'gstin' => '08AABCU9603R1ZM',
        ],
        [
            [
                'stock_item_name' => 'Brass Hinge 4 Inch',
                'hsn_code' => '83024110',
                'billed_qty' => 100,
                'unit' => 'PCS',
                'amount' => 10000.00,
                'gst_rate' => 18.00,
            ],
        ]
    );

    expect($eway['version'])->toBe('1.0.04')
        ->and($eway['billLists'][0]['igstValue'])->toBe(1800.0)
        ->and($eway['billLists'][0]['cgstValue'])->toBe(0)
        ->and($eway['billLists'][0]['docDate'])->toBe('10/05/2026');

    $formatter = new DefaultGstRateFormatter;

    expect($formatter->format('18.00'))->toBe('18')
        ->and($formatter->format('12.50'))->toBe('12.5')
        ->and($formatter->format(''))->toBeNull();
});
