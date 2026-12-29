<?php

namespace OpenTally\BagistoTallySync\Support;

use InvalidArgumentException;

class UpiQrBuilder
{
    /**
     * Build a dynamic NPCI UPI payment URI from integer paise.
     */
    public static function buildFromPaise(
        string $vpa,
        string $payeeName,
        int $amountPaise,
        ?string $transactionNote = null,
        ?string $transactionRef = null,
    ): string {
        if ($amountPaise <= 0) {
            throw new InvalidArgumentException('UPI payment amount must be positive.');
        }

        return self::build(
            $vpa,
            $payeeName,
            PaiseFormatter::toDecimal($amountPaise),
            $transactionNote,
            $transactionRef,
        );
    }

    /**
     * Build a dynamic NPCI UPI payment URI from a decimal INR string.
     */
    public static function build(
        string $vpa,
        string $payeeName,
        string $decimalAmount,
        ?string $transactionNote = null,
        ?string $transactionRef = null,
    ): string {
        $cleanVpa = trim($vpa);

        if (! preg_match('/^[a-zA-Z0-9._-]{2,256}@[a-zA-Z]{2,64}$/', $cleanVpa)) {
            throw new InvalidArgumentException('Invalid UPI VPA address.');
        }

        $paise = PaiseFormatter::fromDecimal($decimalAmount);

        if ($paise <= 0) {
            throw new InvalidArgumentException('UPI payment amount must be positive.');
        }

        $params = [
            'pa' => $cleanVpa,
            'pn' => trim($payeeName),
            'am' => PaiseFormatter::toDecimal($paise),
            'cu' => 'INR',
        ];

        if (
            $transactionNote !== null
            && trim($transactionNote) !== ''
        ) {
            $params['tn'] = mb_substr(trim($transactionNote), 0, 80);
        }

        if (
            $transactionRef !== null
            && trim($transactionRef) !== ''
        ) {
            $params['tr'] = mb_substr(trim($transactionRef), 0, 35);
        }

        return 'upi://pay?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
