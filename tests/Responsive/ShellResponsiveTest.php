<?php

declare(strict_types=1);

use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Illuminate\Support\Facades\Date;
use Laravel\Sanctum\PersonalAccessToken;

/*
 * The app shell on a phone: at 375 px wide no page may scroll sideways, that is, the document is not wider than
 * the window. It runs a real browser against the built assets (`composer test:responsive` builds them first) and
 * stays out of the default `composer test`.
 */

beforeEach(function (): void {
    $household = Household::factory()->create(['name' => 'Home']);
    $this->member = User::factory()->inHousehold($household)->create([
        'name' => 'Sam With A Remarkably Long Name That Should Wrap Rather Than Push The Page Wider',
    ]);
    $partner = User::factory()->inHousehold($household)->create(['name' => 'Alex']);
    $household->update(['payer_id' => $this->member->id]);

    MemberIncome::factory()->create(['user_id' => $this->member->id, 'amount' => Money::of(3640050, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->create(['user_id' => $this->member->id, 'amount' => Money::of(4100000, 'SEK'), 'valid_from' => '2027-01-01']);
    MemberIncome::factory()->create(['user_id' => $partner->id, 'amount' => Money::of(2900000, 'SEK'), 'valid_from' => '2026-08-01']);

    $this->member->createToken('A token with a name long enough to need wrapping on a narrow screen', ['read', 'create', 'update', 'delete']);
    $this->member->createToken('Claude', ['read']);

    // The token pages ask for the password; the browser request runs in this process and shares the session.
    $this->actingAs($this->member)->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()]);
});

it('fits the page inside a phone screen', function (string $url): void {
    $page = visit($url)->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->assertScript('window.innerWidth', 375)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
})->with([
    'home' => '/dashboard',
    'household settings' => '/settings/household',
    'category settings' => '/settings/categories',
    'api tokens' => '/settings/api-tokens',
]);

const SIDEBAR_SECTIONS = [
    [null, ['Hem']],
    ['Hushåll', ['Månader', 'Kostnader', 'Förbrukning', 'Fakturor', 'Skuldboken']],
    ['Personligt', ['Min månad', 'Mina utgifter', 'Mina betalningar', 'Mina skulder']],
    ['Planering', ['Prognos', 'Bolån']],
    ['Uppföljning', ['Statistik', 'Historik']],
    [null, ['Inställningar']],
];

/** Each group of the sidebar as its heading (null when it has none) and the names of its links. */
const SIDEBAR_SECTIONS_SCRIPT = <<<'JS'
    [...document.querySelectorAll('[data-sidebar="content"] [data-sidebar="group"]')].map((group) => [
        group.querySelector('[data-sidebar="group-label"]')?.innerText.trim() ?? null,
        [...group.querySelectorAll('a')].map((link) => link.innerText.trim()),
    ])
    JS;

const VISIBLE_SEPARATORS_SCRIPT = <<<'JS'
    [...document.querySelectorAll('[data-sidebar="content"] [data-sidebar="separator"]')]
        .filter((line) => line.getBoundingClientRect().height > 0).length
    JS;

/** Resolves once the sidebar has the width of the icons and nothing in it moves any more. */
const SIDEBAR_IS_STILL_SCRIPT = <<<'JS'
    (async () => {
        const sidebar = document.querySelector('[data-sidebar="sidebar"]');
        const measure = () => [sidebar, ...sidebar.querySelectorAll('a')].map((element) => {
            const { top, width } = element.getBoundingClientRect();

            return `${top}/${width}`;
        }).join();
        let before = '';
        let same = 0;

        for (let attempt = 0; attempt < 250; attempt++) {
            const now = measure();
            same = now === before && sidebar.getBoundingClientRect().width < 100 ? same + 1 : 0;
            before = now;

            if (same === 5) {
                return true;
            }

            await new Promise((resolve) => setTimeout(resolve, 20));
        }

        throw new Error('The sidebar does not come to rest.');
    })()
    JS;

it('shows the sidebar sections and separates them by a line when collapsed', function (): void {
    $page = visit('/dashboard')->on()->desktop()->assertNoSmoke();
    $page->script(pageRenderedScript());

    expect($page->script(SIDEBAR_SECTIONS_SCRIPT))->toBe(SIDEBAR_SECTIONS);
    $page->assertScript(VISIBLE_SEPARATORS_SCRIPT, 0)
        // Settings lies against the bottom of the menu, not right under the last section.
        ->assertScript(<<<'JS'
            document.querySelector('[data-sidebar="content"]').getBoundingClientRect().bottom
                - [...document.querySelectorAll('[data-sidebar="content"] a')].at(-1).getBoundingClientRect().bottom < 2
            JS);

    $page->click('[data-sidebar="trigger"]');
    $page->script(waitUntilScript("document.querySelector('[data-collapsible=\"icon\"]')"));
    $page->script(SIDEBAR_IS_STILL_SCRIPT);

    // Four lines between the five upper sections and one before Settings, each inside the narrow sidebar.
    $page->assertScript(VISIBLE_SEPARATORS_SCRIPT, 5)
        ->assertScript(<<<'JS'
            [...document.querySelectorAll('[data-sidebar="content"] [data-sidebar="separator"]')].every((line) =>
                line.getBoundingClientRect().right <= document.querySelector('[data-sidebar="content"]').getBoundingClientRect().right)
            JS)
        // Nothing lies on top of an icon, such as the hidden heading of the section below it.
        ->assertScript(<<<'JS'
            [...document.querySelectorAll('[data-sidebar="content"] a')].every((link) => {
                const box = link.getBoundingClientRect();

                return [box.top + 2, box.bottom - 2].every((y) => link.contains(document.elementFromPoint(box.left + box.width / 2, y)));
            })
            JS);
});

it('reaches every icon of the collapsed sidebar in a window that is too short for them', function (): void {
    $page = visit('/dashboard')->resize(1280, 420)->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->click('[data-sidebar="trigger"]');
    $page->script(waitUntilScript("document.querySelector('[data-collapsible=\"icon\"]')"));
    $page->script(SIDEBAR_IS_STILL_SCRIPT);

    // As a wheel does it: only a box that scrolls for the person counts, not one that a script can move.
    $page->assertScript(<<<'JS'
        (() => {
            const box = document.querySelector('[data-sidebar="content"]');
            const link = [...box.querySelectorAll('a')].at(-1);

            return box.scrollHeight > box.clientHeight
                && ['auto', 'scroll'].includes(getComputedStyle(box).overflowY)
                && link.getBoundingClientRect().bottom > box.getBoundingClientRect().bottom;
        })()
        JS)
        ->assertScript(<<<'JS'
            (() => {
                const box = document.querySelector('[data-sidebar="content"]');
                const link = [...box.querySelectorAll('a')].at(-1);
                box.scrollTop = box.scrollHeight;
                const place = link.getBoundingClientRect();

                return link.getAttribute('href') === '/settings/profile'
                    && place.width >= 32
                    && link.contains(document.elementFromPoint(place.left + place.width / 2, place.bottom - 2));
            })()
            JS);
});

it('shows the sidebar sections in the phone menu', function (): void {
    $page = visit('/dashboard')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->click('[data-sidebar="trigger"]');
    $page->script(waitUntilScript("document.querySelector('[data-mobile=\"true\"] a')"));

    expect($page->script(SIDEBAR_SECTIONS_SCRIPT))->toBe(SIDEBAR_SECTIONS);
    $page->assertScript(VISIBLE_SEPARATORS_SCRIPT, 0);
});

it('keeps the new token inside a phone screen and shows it once', function (): void {
    $page = visit('/settings/api-tokens')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->type('#token-name', 'Phone test')
        ->click('#ability-read')
        ->click('#ability-update')
        ->click('button[type="submit"]');

    $page->script(waitUntilScript("document.querySelector('[data-testid=\"new-token\"]')"));

    $page->assertScript('/^\d+\|\w+/.test(document.querySelector(\'[data-testid="new-token"]\').textContent.trim())')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');

    expect(PersonalAccessToken::query()->where('name', 'Phone test')->sole()->abilities)->toBe(['read', 'update']);

    // Copied without a clipboard, as over plain http, and pasted.
    $token = trim((string) $page->script("document.querySelector('[data-testid=\"new-token\"]').textContent"));
    $page->script('Object.defineProperty(navigator, "clipboard", { configurable: true, value: undefined })');
    $page->script('window.command = document.execCommand.bind(document); document.execCommand = () => false');
    $page->click('[data-testid="copy-token"]');
    $page->script(waitUntilScript("document.body.innerText.includes('Den är markerad')"));
    $page->script('document.execCommand = window.command');
    $page->click('[data-testid="copy-token"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"copy-token\"]').innerText.includes('Kopierad')"));
    $page->keys('#token-name', 'Control+V');

    expect($page->script("document.querySelector('#token-name').value"))->toBe($token);

    // Loading the page again does not show it, and the token is in the list.
    $page->navigate('/settings/api-tokens');
    $page->script(pageRenderedScript());

    $page->assertScript('document.querySelector(\'[data-testid="new-token"]\') === null')
        ->assertSee('Phone test');
});

it('makes a token with the lifetime chosen, 90 days unless changed, and marks an expired one', function (): void {
    $this->member->createToken('Old robot', ['read'], Date::now()->subDay());

    $page = visit('/settings/api-tokens')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->assertScript(<<<'JS'
        [...document.querySelectorAll('li')].some((item) => item.innerText.includes('Old robot')
            && item.querySelector('[data-testid="token-expired"]')?.innerText.trim() === 'Upphörd')
        JS)
        ->assertScript(<<<'JS'
            [...document.querySelectorAll('li')].filter((item) => item.querySelector('[data-testid="token-expired"]')).length === 1
            JS)
        ->assertScript("document.querySelector('[data-testid=\"token-lifetime\"]').innerText.includes('90 dagar')");

    $page->type('#token-name', 'Short lived')->click('#ability-read');
    $page->click('#token-lifetime');
    $page->click('[role="option"]:has-text("30 dagar")');
    $page->assertScript("document.querySelector('[data-testid=\"token-lifetime\"]').innerText.includes('30 dagar')");
    $page->click('button[type="submit"]');

    $page->script(waitUntilScript("document.querySelector('[data-testid=\"new-token\"]')"));
    $page->assertScript('document.documentElement.scrollWidth <= window.innerWidth');

    expect(PersonalAccessToken::query()->where('name', 'Short lived')->sole()->expires_at?->toDateString())
        ->toBe(Date::now()->addDays(30)->toDateString());
});

it('shows the running version under the name, and hides it when the sidebar is collapsed', function (): void {
    config()->set('app.version', '1.7.2');
    $version = 'document.querySelector(\'[data-test="app-version"]\')';

    $page = visit('/dashboard')->on()->desktop()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->assertScript($version.'.textContent.trim()', config('app.name').' 1.7.2')
        ->assertScript($version.'.checkVisibility()');

    $page->click('[data-sidebar="trigger"]');
    $page->script(waitUntilScript("document.querySelector('[data-collapsible=\"icon\"]')"));

    $page->assertScript('! '.$version.'.checkVisibility()');
});
