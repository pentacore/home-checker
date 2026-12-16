<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    // A page response renders the app view, which looks every page up in the Vite manifest. A feature test asserts
    // props, so it must not depend on a build of the assets (the Responsive suite is the one that needs it).
    ->beforeEach(fn () => $this->withoutVite())
    ->in('Feature');

// The Responsive suite drives a real browser against the app served from this process, on the built assets.
pest()->browser()->timeout(30_000);

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Responsive');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', fn () => $this->toBe(1));

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * A script that resolves once the JavaScript condition holds, and throws after about five seconds. Run it with
 * `$page->script()` to wait for the app (the browser tests cannot rely on a fixed pause).
 */
function waitUntilScript(string $condition): string
{
    $message = json_encode('Timed out waiting for: '.$condition, JSON_THROW_ON_ERROR);

    return <<<JS
        (async () => {
            for (let attempt = 0; attempt < 250; attempt++) {
                if ({$condition}) {
                    return true;
                }
                await new Promise((resolve) => setTimeout(resolve, 20));
            }
            throw new Error({$message});
        })()
    JS;
}

/**
 * Waits until the Inertia app has mounted and drawn the page's heading.
 */
function pageRenderedScript(): string
{
    return waitUntilScript("document.querySelector('#app')?.__vue_app__ && document.querySelector('h1')");
}

function something(): void
{
    // ..
}
