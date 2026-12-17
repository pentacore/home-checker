<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * @return array<string, string>
 */
function loadTranslations(string $locale): array
{
    /** @var array<string, string> */
    return json_decode(
        (string) file_get_contents(dirname(__DIR__, 3)."/lang/{$locale}.json"),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
}

/**
 * Swedish values that may equal their English key: product names and loanwords.
 *
 * @return list<string>
 */
function sameInBothLanguages(): array
{
    return [
        'API',
        'kWh',
        'Laracasts',
        'MCP',
        'Partner',
        'Passkeys',
        'Period',
        'Person',
        'Status',
        'System',
        'öre',
    ];
}

it('has exactly the same keys in en.json and sv.json', function (): void {
    $english = array_keys(loadTranslations('en'));
    $swedish = array_keys(loadTranslations('sv'));

    expect(array_diff($english, $swedish))->toBe([])
        ->and(array_diff($swedish, $english))->toBe([])
        ->and($english)->not->toBeEmpty();
});

it('maps every English key to itself in en.json', function (): void {
    foreach (loadTranslations('en') as $key => $value) {
        expect($value)->toBe($key);
    }
});

it('has no empty value in sv.json', function (): void {
    foreach (loadTranslations('sv') as $key => $value) {
        expect(mb_trim($value))->not->toBe('', "Empty Swedish value for [{$key}]");
    }
});

it('translates every Swedish value unless it is an allowed loanword', function (): void {
    $untranslated = [];

    foreach (loadTranslations('sv') as $key => $value) {
        if ($value === $key && ! in_array($key, sameInBothLanguages(), true)) {
            $untranslated[] = $key;
        }
    }

    expect($untranslated)->toBe([]);
});

it('keeps the same placeholders in both languages', function (): void {
    $swedish = loadTranslations('sv');

    foreach (loadTranslations('en') as $key => $value) {
        preg_match_all('/:[a-zA-Z_]+/', $value, $english);
        preg_match_all('/:[a-zA-Z_]+/', $swedish[$key] ?? '', $translated);

        $expected = array_map(strtolower(...), $english[0]);
        $actual = array_map(strtolower(...), $translated[0]);
        sort($expected);
        sort($actual);

        expect($actual)->toBe($expected, "Placeholders differ for [{$key}]");
    }
});

it('has no keys that differ only by capitalisation', function (): void {
    $keys = array_keys(loadTranslations('en'));
    $lowered = array_map(mb_strtolower(...), $keys);

    expect(array_diff_key($keys, array_unique($lowered)))->toBe([]);
});

it('has a translation for every literal key the frontend looks up', function (): void {
    $directory = dirname(__DIR__, 3).'/resources/js';
    $skipped = ['typefinder', 'wayfinder', 'actions', 'routes'];
    $known = loadTranslations('en');
    $missing = [];

    foreach (Finder::create()->files()->in($directory)->name(['*.vue', '*.ts'])->notName('*.test.ts') as $file) {
        if (array_intersect($skipped, explode('/', $file->getRelativePath())) !== []) {
            continue;
        }

        $source = $file->getContents();

        // t('Key') and t("Key"), and the English text kept in layout, navigation and tab options
        // such as `title: 'Profile'` that the component passes through t() when it renders.
        $patterns = [
            '/\bt\(\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")/',
            '/\b(?:title|description|buttonText|label)\s*:\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")/',
        ];

        // plural(t, count, 'one key', 'other key'): both keys are looked up.
        preg_match_all('/\bplural\(\s*t\s*,\s*[^,]+,\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*,\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $source, $plurals, PREG_SET_ORDER);

        foreach ($plurals as $plural) {
            foreach ([$plural[1], $plural[2]] as $key) {
                if (! array_key_exists(stripcslashes($key), $known)) {
                    $missing[] = "{$file->getRelativePathname()}: {$key}";
                }
            }
        }

        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $source, $matches, PREG_SET_ORDER);

            foreach ($matches as $match) {
                $key = stripcslashes($match[1] !== '' ? $match[1] : ($match[2] ?? ''));

                if ($key !== '' && ! array_key_exists($key, $known)) {
                    $missing[] = "{$file->getRelativePathname()}: {$key}";
                }
            }
        }
    }

    expect($missing)->toBe([]);
});

it('has a translation for every literal key the backend looks up', function (): void {
    $known = loadTranslations('en');
    $missing = [];

    foreach (Finder::create()->files()->in(dirname(__DIR__, 3).'/app')->name('*.php') as $file) {
        preg_match_all('/(?<![\w>:$])(?:__|trans)\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $file->getContents(), $matches);

        foreach ($matches[1] as $raw) {
            $key = stripcslashes($raw);

            // `validation.*` is a PHP array key of lang/{locale}/validation.php, not a JSON key.
            if ($key !== '' && ! str_starts_with($key, 'validation.') && ! array_key_exists($key, $known)) {
                $missing[] = "{$file->getRelativePathname()}: {$key}";
            }
        }
    }

    expect($missing)->toBe([]);
});
