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

    MemberIncome::factory()->create(['user_id' => $this->member->id, 'amount' => Money::of(3800050, 'SEK'), 'valid_from' => '2026-08-01']);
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
    'api tokens' => '/settings/api-tokens',
]);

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
