<?php

namespace OpenTally\BagistoTallySync\Support;

class SignPresenter
{
    /**
     * Determine whether a signed Tally amount represents a Debit balance.
     */
    public static function isDebit(int|string $signedAmount): bool
    {
        return self::sign($signedAmount) < 0;
    }

    /**
     * Determine whether a signed Tally amount represents a Credit balance.
     */
    public static function isCredit(int|string $signedAmount): bool
    {
        return self::sign($signedAmount) > 0;
    }

    /**
     * Return canonical Dr or Cr polarity suffix for a signed Tally amount.
     */
    public static function polarity(int|string $signedAmount): string
    {
        $sign = self::sign($signedAmount);

        if ($sign < 0) {
            return 'Dr';
        }

        if ($sign > 0) {
            return 'Cr';
        }

        return '';
    }

    /**
     * Return the unsigned absolute decimal string for a signed Tally amount.
     */
    public static function absoluteDecimal(int|string $signedAmount): string
    {
        $decimal = is_int($signedAmount)
            ? PaiseFormatter::toDecimal($signedAmount)
            : self::normalizeDecimal($signedAmount);

        return ltrim($decimal, '+-');
    }

    /**
     * Format a signed paise amount with INR grouping and Dr or Cr suffix.
     */
    public static function presentFromPaise(int $paise, bool $withSymbol = true): string
    {
        return self::presentFromDecimal(PaiseFormatter::toDecimal($paise), $withSymbol);
    }

    /**
     * Format a signed SQL decimal amount with INR grouping and Dr or Cr suffix.
     */
    public static function presentFromDecimal(string $decimal, bool $withSymbol = true): string
    {
        $normalized = self::normalizeDecimal($decimal);

        $absolute = ltrim($normalized, '+-');

        $formatted = PaiseFormatter::formatInrDecimal($absolute, $withSymbol);

        $polarity = self::polarity($normalized);

        return $polarity === '' ? $formatted : "{$formatted} {$polarity}";
    }

    /**
     * Classify a signed Tally amount as receivable, payable, or settled.
     */
    public static function receivableOrPayable(int|string $signedAmount): string
    {
        $sign = self::sign($signedAmount);

        if ($sign < 0) {
            return 'receivable';
        }

        if ($sign > 0) {
            return 'payable';
        }

        return 'settled';
    }

    /**
     * Compute the numeric sign (-1, 0, or 1) without floating-point precision loss.
     */
    protected static function sign(int|string $signedAmount): int
    {
        if (is_int($signedAmount)) {
            return $signedAmount <=> 0;
        }

        $trimmed = trim($signedAmount);

        $negative = str_starts_with($trimmed, '-');

        $digitsOnly = preg_replace('/[^0-9]/', '', $trimmed);

        if (
            $digitsOnly === ''
            || trim($digitsOnly, '0') === ''
        ) {
            return 0;
        }

        return $negative ? -1 : 1;
    }

    /**
     * Normalize a decimal string to two fractional digits while preserving sign.
     */
    protected static function normalizeDecimal(string $decimal): string
    {
        $trimmed = trim($decimal);

        $negative = str_starts_with($trimmed, '-');

        $unsigned = ltrim($trimmed, '+-');

        $parts = explode('.', $unsigned, 2);

        $whole = ltrim($parts[0], '0');

        $whole = $whole === '' ? '0' : $whole;

        $fraction = isset($parts[1])
            ? str_pad(substr($parts[1], 0, 2), 2, '0', STR_PAD_RIGHT)
            : '00';

        if (
            $whole === '0'
            && $fraction === '00'
        ) {
            return '0.00';
        }

        return ($negative ? '-' : '').$whole.'.'.$fraction;
    }
}
