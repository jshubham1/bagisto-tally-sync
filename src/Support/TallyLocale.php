<?php

namespace OpenTally\BagistoTallySync\Support;

class TallyLocale
{
    /**
     * Supported UI and reminder template locale codes.
     *
     * @var array<int, string>
     */
    public const SUPPORTED = [
        'en',
        'hi_Latn',
        'hi_IN',
    ];

    /**
     * Default package locale code.
     *
     * @var string
     */
    public const DEFAULT_LOCALE = 'en';

    /**
     * English locale code.
     *
     * @var string
     */
    public const ENGLISH = 'en';

    /**
     * Hinglish locale code.
     *
     * @var string
     */
    public const HINGLISH = 'hi_Latn';

    /**
     * Hindi Devanagari locale code.
     *
     * @var string
     */
    public const HINDI = 'hi_IN';

    /**
     * Active scoped locale for Tally Sync package translations.
     */
    private static string $current = self::DEFAULT_LOCALE;

    /**
     * Set the active scoped locale, falling back to English for unsupported codes.
     */
    public static function set(string $locale): void
    {
        self::$current = self::isSupported($locale) ? $locale : self::DEFAULT_LOCALE;
    }

    /**
     * Return the active scoped locale code.
     */
    public static function code(): string
    {
        return self::$current;
    }

    /**
     * Reset the active scoped locale back to English.
     */
    public static function reset(): void
    {
        self::$current = self::DEFAULT_LOCALE;
    }

    /**
     * Determine whether a locale code is supported by the package.
     */
    public static function isSupported(string $locale): bool
    {
        return in_array($locale, self::SUPPORTED, true);
    }

    /**
     * Normalize an arbitrary locale string into a supported package locale code.
     */
    public static function normalize(?string $locale): string
    {
        if (
            $locale !== null
            && self::isSupported($locale)
        ) {
            return $locale;
        }

        return self::DEFAULT_LOCALE;
    }

    /**
     * Translate a package key using the active scoped locale with English fallback.
     *
     * @param  array<string, mixed>  $replace
     */
    public static function translate(string $key, array $replace = [], ?string $locale = null): string
    {
        $targetLocale = $locale !== null
            && self::isSupported($locale)
            ? $locale
            : self::$current;

        $translated = trans($key, $replace, $targetLocale);

        if (
            is_string($translated)
            && $translated === $key
            && $targetLocale !== self::DEFAULT_LOCALE
        ) {
            $fallback = trans($key, $replace, self::DEFAULT_LOCALE);

            return is_string($fallback) ? $fallback : $key;
        }

        return is_string($translated) ? $translated : $key;
    }
}
