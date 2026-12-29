<?php

namespace OpenTally\BagistoTallySync\Support;

use InvalidArgumentException;
use OverflowException;

class PaiseFormatter
{
    /**
     * Maximum positive signed 64-bit integer magnitude as decimal digits.
     *
     * @var string
     */
    private const MAX_POSITIVE_DIGITS = '9223372036854775807';

    /**
     * Maximum negative signed 64-bit integer magnitude as decimal digits.
     *
     * @var string
     */
    private const MAX_NEGATIVE_DIGITS = '9223372036854775808';

    /**
     * Convert signed integer paise into a canonical two-decimal SQL string without float loss.
     */
    public static function toDecimal(int $paise): string
    {
        $negative = $paise < 0;

        $digits = $negative ? substr((string) $paise, 1) : (string) $paise;

        $padded = str_pad($digits, 3, '0', STR_PAD_LEFT);

        $whole = substr($padded, 0, -2);

        $fraction = substr($padded, -2);

        return ($negative ? '-' : '').$whole.'.'.$fraction;
    }

    /**
     * Parse a decimal currency representation into exact signed integer paise.
     */
    public static function fromDecimal(string|int|float $amount): int
    {
        $raw = is_float($amount)
            ? sprintf('%.6F', $amount)
            : (string) $amount;

        $normalized = str_replace([',', ' ', '₹'], '', trim($raw));

        if (! preg_match('/^([+-])?(\d+)(?:\.(\d+))?$/', $normalized, $matches)) {
            throw new InvalidArgumentException("Invalid decimal amount: {$raw}");
        }

        $negative = ($matches[1] ?? '') === '-';

        $whole = ltrim($matches[2], '0');

        $whole = $whole === '' ? '0' : $whole;

        $fractionRaw = $matches[3] ?? '';

        $fractionTwo = str_pad(substr($fractionRaw, 0, 2), 2, '0', STR_PAD_RIGHT);

        $carry = strlen($fractionRaw) > 2
            && (int) $fractionRaw[2] >= 5;

        $combined = ltrim($whole.$fractionTwo, '0');

        $combined = $combined === '' ? '0' : $combined;

        if ($carry) {
            $combined = self::incrementDecimalDigits($combined);
        }

        if ($combined === '0') {
            return 0;
        }

        $limit = $negative ? self::MAX_NEGATIVE_DIGITS : self::MAX_POSITIVE_DIGITS;

        if (self::compareUnsignedDigits($combined, $limit) > 0) {
            throw new OverflowException("Amount overflows 64-bit integer paise: {$raw}");
        }

        if (
            $negative
            && $combined === self::MAX_NEGATIVE_DIGITS
        ) {
            return PHP_INT_MIN;
        }

        $value = (int) $combined;

        return $negative ? -$value : $value;
    }

    /**
     * Format signed integer paise using Indian numbering system grouping.
     */
    public static function formatInr(int $paise, bool $withSymbol = true): string
    {
        $decimal = self::toDecimal($paise);

        return self::formatInrDecimal($decimal, $withSymbol);
    }

    /**
     * Format a signed two-decimal string using Indian numbering system grouping.
     */
    public static function formatInrDecimal(string $decimal, bool $withSymbol = true): string
    {
        $trimmed = trim($decimal);

        $negative = str_starts_with($trimmed, '-');

        $unsigned = $negative ? substr($trimmed, 1) : ltrim($trimmed, '+');

        $parts = explode('.', $unsigned, 2);

        $whole = $parts[0] === '' ? '0' : $parts[0];

        $fraction = isset($parts[1])
            ? str_pad(substr($parts[1], 0, 2), 2, '0', STR_PAD_RIGHT)
            : '00';

        $grouped = self::groupIndianDigits($whole);

        $prefix = ($negative ? '-' : '').($withSymbol ? '₹' : '');

        return $prefix.$grouped.'.'.$fraction;
    }

    /**
     * Group integer digits according to the Indian lakh and crore system.
     */
    protected static function groupIndianDigits(string $digits): string
    {
        if (strlen($digits) <= 3) {
            return $digits;
        }

        $lastThree = substr($digits, -3);

        $leading = substr($digits, 0, -3);

        $groupedLeading = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $leading);

        return $groupedLeading.','.$lastThree;
    }

    /**
     * Increment a non-negative integer digit string by one.
     */
    protected static function incrementDecimalDigits(string $digits): string
    {
        $chars = str_split($digits);

        for ($index = count($chars) - 1; $index >= 0; $index--) {
            if ($chars[$index] !== '9') {
                $chars[$index] = (string) ((int) $chars[$index] + 1);

                return implode('', $chars);
            }

            $chars[$index] = '0';
        }

        return '1'.implode('', $chars);
    }

    /**
     * Compare two unsigned canonical decimal digit strings.
     */
    protected static function compareUnsignedDigits(string $left, string $right): int
    {
        $lenDiff = strlen($left) <=> strlen($right);

        if ($lenDiff !== 0) {
            return $lenDiff;
        }

        return strcmp($left, $right);
    }
}
