<?php

use OpenTally\BagistoTallySync\Support\SignPresenter;

// ============================================================================
// Canonical Tally Debit And Credit Sign Presentation
// ============================================================================

it('presents negative amounts as debit receivables and positive amounts as credit payables', function () {
    expect(SignPresenter::isDebit(-150050))->toBeTrue()
        ->and(SignPresenter::isCredit(-150050))->toBeFalse()
        ->and(SignPresenter::polarity(-150050))->toBe('Dr')
        ->and(SignPresenter::receivableOrPayable(-150050))->toBe('receivable')
        ->and(SignPresenter::presentFromPaise(-150050))->toBe('₹1,500.50 Dr')
        ->and(SignPresenter::isCredit(275000))->toBeTrue()
        ->and(SignPresenter::isDebit(275000))->toBeFalse()
        ->and(SignPresenter::polarity(275000))->toBe('Cr')
        ->and(SignPresenter::receivableOrPayable(275000))->toBe('payable')
        ->and(SignPresenter::presentFromPaise(275000))->toBe('₹2,750.00 Cr');
});

it('presents zero and sql decimal boundary strings cleanly', function () {
    expect(SignPresenter::polarity(0))->toBe('')
        ->and(SignPresenter::receivableOrPayable('0.00'))->toBe('settled')
        ->and(SignPresenter::presentFromPaise(0))->toBe('₹0.00')
        ->and(SignPresenter::presentFromDecimal('-123456.78'))->toBe('₹1,23,456.78 Dr')
        ->and(SignPresenter::presentFromDecimal('92233720368547758.07', false))->toBe('92,23,37,20,36,85,47,758.07 Cr')
        ->and(SignPresenter::presentFromPaise(PHP_INT_MIN, false))->toBe('92,23,37,20,36,85,47,758.08 Dr')
        ->and(SignPresenter::absoluteDecimal('-50.25'))->toBe('50.25');
});
