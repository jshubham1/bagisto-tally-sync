<?php

namespace OpenTally\BagistoTallySync\Support;

class InputNormalizer
{
    /**
     * Convert empty strings to null while trimming optional whitespace.
     */
    public static function nullableString(mixed $value, ?int $maxLength = null): ?string
    {
        if ($value === null) {
            return null;
        }

        $string = trim((string) $value);

        if ($string === '') {
            return null;
        }

        return $maxLength !== null ? mb_substr($string, 0, $maxLength) : $string;
    }

    /**
     * Normalize an optional date string to Y-m-d or null when empty.
     */
    public static function nullableDate(mixed $value): ?string
    {
        $clean = self::nullableString($value);

        if ($clean === null) {
            return null;
        }

        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $clean, $matches)) {
            return "{$matches[1]}-{$matches[2]}-{$matches[3]}";
        }

        return $clean;
    }

    /**
     * Normalize an optional integer field, returning null for empty strings.
     */
    public static function nullableInt(mixed $value): ?int
    {
        if (
            $value === null
            || $value === ''
        ) {
            return null;
        }

        return (int) $value;
    }

    /**
     * Normalize an optional numeric decimal string, returning null for empty strings.
     */
    public static function nullableDecimal(mixed $value, int $scale = 2): ?string
    {
        if (
            $value === null
            || $value === ''
        ) {
            return null;
        }

        return number_format((float) $value, $scale, '.', '');
    }

    /**
     * Resolve a SQL two-decimal string from an integer paise field or decimal fallback.
     */
    public static function amountFromPaiseOrDecimal(array $row, string $paiseKey, string $decimalKey, string $default = '0.00'): string
    {
        if (
            array_key_exists($paiseKey, $row)
            && $row[$paiseKey] !== null
            && $row[$paiseKey] !== ''
        ) {
            return PaiseFormatter::toDecimal((int) $row[$paiseKey]);
        }

        if (
            array_key_exists($decimalKey, $row)
            && $row[$decimalKey] !== null
            && $row[$decimalKey] !== ''
        ) {
            return PaiseFormatter::toDecimal(PaiseFormatter::fromDecimal((string) $row[$decimalKey]));
        }

        return $default;
    }

    /**
     * Resolve a nullable SQL two-decimal string from an integer paise field or decimal fallback.
     */
    public static function nullableAmountFromPaiseOrDecimal(array $row, string $paiseKey, string $decimalKey): ?string
    {
        if (
            array_key_exists($paiseKey, $row)
            && $row[$paiseKey] !== null
            && $row[$paiseKey] !== ''
        ) {
            return PaiseFormatter::toDecimal((int) $row[$paiseKey]);
        }

        if (
            array_key_exists($decimalKey, $row)
            && $row[$decimalKey] !== null
            && $row[$decimalKey] !== ''
        ) {
            return PaiseFormatter::toDecimal(PaiseFormatter::fromDecimal((string) $row[$decimalKey]));
        }

        return null;
    }
}
