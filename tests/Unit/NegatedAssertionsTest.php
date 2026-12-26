<?php

declare(strict_types=1);

/**
 * The lines of the code where `not->toContain()` gets more than one needle. Pest fails such an assertion only when all of
 * them are found, so it passes when just one leaks, and always when the second is meant as a message.
 *
 * @return list<int>
 */
function negatedWithManyNeedles(string $code): array
{
    $tokens = array_values(array_filter(PhpToken::tokenize($code), fn (PhpToken $token): bool => ! $token->isIgnorable()));
    $lines = [];

    foreach ($tokens as $at => $token) {
        if (! in_array($token->text, ['toContain', 'toContainEqual'], true) || ($tokens[$at - 2]->text ?? '') !== 'not' || ($tokens[$at + 1]->text ?? '') !== '(') {
            continue;
        }

        $depth = 0;

        for ($next = $at + 1; isset($tokens[$next]); $next++) {
            $text = $tokens[$next]->text;
            $depth += in_array($text, ['(', '[', '{', '#[', '{$', '${'], true) ? 1 : (in_array($text, [')', ']', '}'], true) ? -1 : 0);

            if ($depth === 0) {
                break;
            }

            // A comma before the closing parenthesis ends the only needle.
            if ($depth === 1 && ($text === '...' || ($text === ',' && $tokens[$next + 1]->text !== ')'))) {
                $lines[] = $token->line;

                break;
            }
        }
    }

    return $lines;
}

it('gives each needle that must be missing an assertion of its own', function (): void {
    $found = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            foreach (negatedWithManyNeedles((string) file_get_contents($file->getPathname())) as $line) {
                $found[] = $file->getPathname().':'.$line;
            }
        }
    }

    expect($found)->toBe([]);
});

it('finds more needles than one in an assertion', function (string $assertion, bool $refused): void {
    expect(negatedWithManyNeedles('<?php expect($text)'.$assertion.';'))->toHaveCount($refused ? 1 : 0);
})->with([
    'two' => ["->not->toContain('a', 'b')", true],
    'a message' => ['->not->toContain($needle, "Leaked {$needle}")', true],
    'over lines' => ["->not\n->toContain(\n'a',\n'b',\n)", true],
    'spread' => ['->not->toContain(...$needles)', true],
    'one' => ["->not->toContain('a, b')", false],
    'one with a call' => ["->not->toContain(str_replace('a', 'b', \$c))", false],
    'one with a comma after it' => ["->not->toContain(\n'a',\n)", false],
    'all of them wanted' => ["->toContain('a', 'b')", false],
]);
