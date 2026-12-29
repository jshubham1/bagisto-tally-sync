<?php

namespace OpenTally\BagistoTallySync\Contracts;

interface GstRateFormatterContract
{
    /**
     * Format a numeric Tally GST rate string for storefront or catalog storage.
     */
    public function format(?string $rate): ?string;
}
