<?php

use OpenTally\BagistoTallySync\Support\GstValidator;

// ============================================================================
// Indian GSTIN Mod-36 Checksum Validation
// ============================================================================

it('validates real 15-character Indian GSTINs using Mod-36 checksum verification', function () {
    $validPrefix = '08AABCU9603R1Z';

    $checksum = GstValidator::computeChecksum($validPrefix);

    expect($checksum)->toBeString()
        ->and(strlen($checksum))->toBe(1)
        ->and(GstValidator::isValidGstin($validPrefix.$checksum))->toBeTrue()
        ->and(GstValidator::isValidGstin(strtolower($validPrefix.$checksum)))->toBeTrue();

    $wrongChecksum = $checksum === 'A' ? 'B' : 'A';

    expect(GstValidator::isValidGstin($validPrefix.$wrongChecksum))->toBeFalse()
        ->and(GstValidator::isValidGstin('98AABCU9603R1Z'.$checksum))->toBeFalse()
        ->and(GstValidator::isValidGstin('08AABCU9603R1'))->toBeFalse()
        ->and(GstValidator::isValidGstin(''))->toBeFalse()
        ->and(GstValidator::isValidGstin(null))->toBeFalse();
});

// ============================================================================
// State Code Resolution And Intra-State Versus Inter-State Classification
// ============================================================================

it('resolves Indian GST state codes and distinguishes intra-state from inter-state supply', function () {
    $rjGstin = '08AABCU9603R1Z'.GstValidator::computeChecksum('08AABCU9603R1Z');

    $dlGstin = '07AAACR5055K1Z'.GstValidator::computeChecksum('07AAACR5055K1Z');

    expect(GstValidator::resolveStateCode($rjGstin, null))->toBe('08')
        ->and(GstValidator::resolveStateCode(null, 'Rajasthan'))->toBe('08')
        ->and(GstValidator::resolveStateCode(null, 'NCT of Delhi'))->toBe('07')
        ->and(GstValidator::resolveStateCode(null, 'Orissa'))->toBe('21')
        ->and(GstValidator::resolveStateCode(null, '27-Maharashtra'))->toBe('27')
        ->and(GstValidator::isInterState($rjGstin, 'Rajasthan', null, 'Rajasthan'))->toBeFalse()
        ->and(GstValidator::isInterState($rjGstin, 'Rajasthan', $dlGstin, 'Delhi'))->toBeTrue()
        ->and(GstValidator::isInterState(null, 'Rajasthan', null, 'Maharashtra'))->toBeTrue()
        ->and(GstValidator::isInterState(null, null, null, null))->toBeNull();
});
