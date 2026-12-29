<?php

use OpenTally\BagistoTallySync\Support\TallyLocale;

if (! function_exists('tally_t')) {
    /**
     * Translate a Tally Sync localization key using the scoped TallyLocale context.
     *
     * @param  array<string, mixed>  $replace
     */
    function tally_t(string $key, array $replace = [], ?string $locale = null): string
    {
        return TallyLocale::translate($key, $replace, $locale);
    }
}
