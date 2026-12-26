<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Monolog\Handler\StreamHandler;
use Pest\Plugins\Shard;
use Symfony\Component\Console\Input\ArgvInput;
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
    ->beforeEach(function (): void {
        $this->withoutVite();

        // A test fakes the HTTP calls it expects; a call it did not fake fails instead of reaching the network.
        Http::preventStrayRequests();
    })
    ->in('Feature');

// The Responsive suite drives a real browser against the app served from this process, on the built assets.
pest()->browser()->timeout(30_000);

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Responsive');

// CI splits both runs with `--shard`, and `--update-shards` rewrites the whole file of timings with only the classes it ran.
// So the Responsive suite, which runs by itself, has a file of its own beside `tests/.pest/shards.json`.
if (new ArgvInput()->getParameterOption('--testsuite') === 'Responsive') {
    Shard::useTimingsFile('shards-responsive.json');
}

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
 * What the application writes to its log while the callback runs, with the arguments of calls in the traces as PHP has them
 * by default: the ini settings that leave them out are off here. The call the test itself makes is left out, since its
 * arguments start with the body it sends, and no request from outside has it.
 */
function loggedDuring(Closure $callback): string
{
    $stream = fopen('php://memory', 'w+');
    config(['logging.default' => 'probe', 'logging.channels.probe' => ['driver' => 'monolog', 'handler' => StreamHandler::class, 'handler_with' => ['stream' => $stream]]]);
    ini_set('zend.exception_ignore_args', '0');
    ini_set('zend.exception_string_param_max_len', '15');

    try {
        $callback();
    } finally {
        ini_restore('zend.exception_ignore_args');
        ini_restore('zend.exception_string_param_max_len');
    }

    rewind($stream);

    return (string) preg_replace('/^#\d+ \S+MakesHttpRequests\.php\(\d+\): \S+TestCase->call\(.*$/m', '', (string) stream_get_contents($stream));
}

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
 * Scrolls every table that is wider than its box to the end, and returns what is wrong with its first column: a cell that
 * did not stay at the left edge, lets the cells beneath it show through or leaves less than half of the box for them.
 */
function firstColumnStaysScript(): string
{
    return <<<'JS'
        (() => {
            const wrong = [];
            const wide = [...document.querySelectorAll('main table')].filter((table) => table.checkVisibility()
                && table.parentElement.scrollWidth > table.parentElement.clientWidth);

            if (wide.length === 0) {
                wrong.push('no table is wider than its box');
            }

            for (const table of wide) {
                const box = table.parentElement;
                box.scrollLeft = box.scrollWidth;

                for (const cell of table.querySelectorAll('tr > :first-child:not([colspan])')) {
                    const place = cell.getBoundingClientRect();
                    const context = document.createElement('canvas').getContext('2d');
                    context.fillStyle = getComputedStyle(cell).backgroundColor;
                    context.fillRect(0, 0, 1, 1);

                    if (Math.abs(place.left - box.getBoundingClientRect().left) > 2) {
                        wrong.push(`${cell.innerText}: moved`);
                    }
                    if (context.getImageData(0, 0, 1, 1).data[3] !== 255) {
                        wrong.push(`${cell.innerText}: see-through`);
                    }
                    if (place.width > box.clientWidth / 2) {
                        wrong.push(`${cell.innerText}: ${place.width} px wide`);
                    }
                }
            }

            return wrong;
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
