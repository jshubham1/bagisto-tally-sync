<?php

/**
 * Flatten a nested translation array into dot-notated keys.
 *
 * @param  array<string, mixed>  $data
 * @return array<string, string>
 */
function flattenTallyTranslations(array $data, string $prefix = ''): array
{
    $flat = [];

    foreach ($data as $key => $value) {
        $fullKey = $prefix === '' ? (string) $key : "{$prefix}.{$key}";

        if (is_array($value)) {
            $flat = array_merge($flat, flattenTallyTranslations($value, $fullKey));
        } else {
            $flat[$fullKey] = (string) $value;
        }
    }

    return $flat;
}

/**
 * Extract sorted Laravel placeholder tokens from a translation string.
 *
 * @return array<int, string>
 */
function extractTallyPlaceholders(string $text): array
{
    preg_match_all('/(?<![a-zA-Z0-9_]):([a-zA-Z][a-zA-Z0-9_]*)/', $text, $matches);

    $tokens = array_values(array_unique($matches[1]));

    sort($tokens);

    return $tokens;
}

// ============================================================================
// Three-Locale Key And Placeholder Parity
// ============================================================================

it('maintains 100 percent key and placeholder parity across en, hi_Latn, and hi_IN', function () {
    $langDir = dirname(__DIR__, 2).'/src/Resources/lang';

    $en = flattenTallyTranslations(require "{$langDir}/en/app.php");

    $hinglish = flattenTallyTranslations(require "{$langDir}/hi_Latn/app.php");

    $hindi = flattenTallyTranslations(require "{$langDir}/hi_IN/app.php");

    $enKeys = array_keys($en);

    expect($enKeys)->not->toBeEmpty()
        ->and(array_diff($enKeys, array_keys($hinglish)))->toBeEmpty()
        ->and(array_diff(array_keys($hinglish), $enKeys))->toBeEmpty()
        ->and(array_diff($enKeys, array_keys($hindi)))->toBeEmpty()
        ->and(array_diff(array_keys($hindi), $enKeys))->toBeEmpty();

    foreach ($enKeys as $key) {
        expect(trim($en[$key]))->not->toBe('')
            ->and(trim($hinglish[$key]))->not->toBe('')
            ->and(trim($hindi[$key]))->not->toBe('');

        $expectedPlaceholders = extractTallyPlaceholders($en[$key]);

        expect(extractTallyPlaceholders($hinglish[$key]))->toBe($expectedPlaceholders)
            ->and(extractTallyPlaceholders($hindi[$key]))->toBe($expectedPlaceholders);
    }
});

it('uses dynamic company placeholders in reminder templates across all three locales', function () {
    $langDir = dirname(__DIR__, 2).'/src/Resources/lang';

    foreach (['en', 'hi_Latn', 'hi_IN'] as $locale) {
        $messages = flattenTallyTranslations(require "{$langDir}/{$locale}/app.php");

        expect($messages['ageing.reminder-template'])
            ->toContain(':company')
            ->toContain(':party')
            ->toContain(':amount')
            ->toContain(':bill')
            ->toContain(':due_date')
            ->toContain(':url');
    }
});
