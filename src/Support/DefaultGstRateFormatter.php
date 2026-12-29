<?php

namespace OpenTally\BagistoTallySync\Support;

use OpenTally\BagistoTallySync\Contracts\GstRateFormatterContract;

class DefaultGstRateFormatter implements GstRateFormatterContract
{
    /**
     * Format a numeric Tally GST rate string as a clean trimmed decimal value.
     */
    public function format(?string $rate): ?string
    {
        if (
            $rate === null
            || trim($rate) === ''
        ) {
            return null;
        }

        $numeric = number_format((float) $rate, 2, '.', '');

        return rtrim(rtrim($numeric, '0'), '.');
    }
}
