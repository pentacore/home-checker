<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\MonthOpener;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/*
 * The dashboard and the month pages on a phone: nothing may push the page wider than the window (the lines table
 * scrolls inside its own box), and a line is changed through the API from the browser session.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    // The browser reaches the app on a random local port; Sanctum treats a request as first party by host and port.
    config()->set('sanctum.stateful', ['127.0.0.1:*']);

    $household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 10000]);
    $this->member = User::factory()->inHousehold($household)->create(['name' => 'Sam', 'locale' => 'en']);
    $partner = User::factory()->inHousehold($household)->create(['name' => 'Alex With A Remarkably Long Name That Should Wrap']);
    $household->update(['payer_id' => $this->member->id]);
    MemberIncome::factory()->for($this->member)->create(['amount' => Money::of(3800000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($partner)->create(['amount' => Money::of(2100000, 'SEK'), 'valid_from' => '2026-08-01']);

    $group = CostGroup::factory()->for($household)->create(['name' => 'Boende']);
    $this->rent = CostItem::factory()->for($household)->for($group, 'group')->create([
        'name' => 'Avgift till bostadsrättsföreningen med ett mycket långt namn som måste radbrytas',
    ]);
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 784550, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);

    $november = CostMonth::factory()->for($household)->participant([
        'override_minor' => 263000,
        'override_reason' => 'The sheet used 36 % for this month, kept as it was paid',
    ])->create(['month' => '2026-11-01']);
    $this->rentLine = CostMonthLine::factory()->for($november, 'month')->forItem($this->rent)->create(['planned_minor' => 784550, 'base_minor' => 784550, 'sort_order' => 1]);
    CostMonthLine::factory()->for($november, 'month')->create([
        'item_name' => 'Netflix',
        'currency' => 'EUR',
        'planned_minor' => 1299,
        'actual_minor' => 1299,
        'rate' => '11.4825',
        'rate_date' => '2026-11-01',
        'base_minor' => 14916,
        'sort_order' => 2,
    ]);
    CostMonthLine::factory()->for($november, 'month')->create([
        'item_name' => 'Spotify',
        'currency' => 'EUR',
        'planned_minor' => 1099,
        'base_minor' => null,
        'sort_order' => 3,
    ]);

    $this->actingAs($this->member);
});

it('fits the dashboard, months list and a month page inside a phone screen', function (string $url): void {
    $page = visit($url)->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->assertScript('window.innerWidth', 375)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
})->with([
    'home' => '/dashboard',
    'months' => '/months',
    'an open month with a foreign line' => '/months/2026-11',
    'a planned month' => '/months/2027-02',
]);

it('shows the override reason and the pending conversion on the month page', function (): void {
    $page = visit('/months/2026-11')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->assertSee('The sheet used 36 % for this month, kept as it was paid')
        ->assertSee('1 line is waiting for an exchange rate')
        ->assertSee('Waiting for a rate')
        ->assertScript("document.querySelector('[data-line=\"Netflix\"] [data-testid=\"line-conversion\"]').textContent.includes('11.4825')");
});

it('keeps the costs in sight while the lines are scrolled sideways', function (string $colorScheme): void {
    $page = visit('/months/2026-11')->on()->mobile();
    $page->script("document.documentElement.classList.toggle('dark', '{$colorScheme}' === 'dark')");
    $page->script(pageRenderedScript());

    expect($page->script(firstColumnStaysScript()))->toBe([]);
    // The name of a group and its subtotal stay too.
    $page->assertScript(<<<'JS'
        (() => {
            const box = document.querySelector('[data-testid="month-lines"]');
            const group = box.querySelector('th[scope="colgroup"] > *').getBoundingClientRect();

            return box.scrollLeft > 0 && group.left >= box.getBoundingClientRect().left && group.right <= box.getBoundingClientRect().right;
        })()
        JS);
})->with(['light', 'dark']);

it('edits a line actual in the browser', function (): void {
    $page = visit('/months/2026-11')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->click('[data-line^="Avgift"] [data-testid="edit-line"]');
    $page->script(waitUntilScript("document.querySelector('#line-actual')"));

    $page->type('#line-actual', '8 100')->click('[data-testid="save-line"]');
    $page->script(waitUntilScript("document.querySelector('[data-line^=\"Avgift\"] [data-testid=\"line-actual\"]')?.textContent.includes('8,100.00')"));

    expect($this->rentLine->fresh()->actual_minor)->toBe(810000)
        ->and($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();
});

it('sets the transfer by hand, marks it received and names the lines that stop a close', function (): void {
    // The rate source is down, so the line in euros that waits for its rate keeps the month open.
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 500)]);

    $page = visit('/months/2026-11')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    // A blank reason is refused in the form, before any request.
    $page->click('[data-testid="set-override"]');
    $page->script(waitUntilScript("document.querySelector('#override-reason')"));
    $page->type('#override-amount', '2 500')->type('#override-reason', ' ')->click('button[type="submit"]:has-text("Save")');
    $page->script(waitUntilScript("document.body.innerText.includes('Say why the transfer is set by hand.')"));

    $page->type('#override-reason', 'Alex paid the cleaner')->click('button[type="submit"]:has-text("Save")');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"override-banner\"]')?.textContent.includes('Alex paid the cleaner')"));

    $page->click('[data-testid="transfer-received"]');
    $page->script(waitUntilScript("document.querySelector('label[for^=\"transfer-received\"]')?.textContent.includes('Received December')"));

    // The API's 422 names the line; the page lists it under the message.
    $page->click('[data-testid="close-month"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"refused-lines\"]')?.textContent.includes('Spotify')"));

    $month = CostMonth::query()->where('month', '2026-11-01')->sole();

    $transfer = $month->participants()->sole();

    expect($transfer->override_minor)->toBe(250000)
        ->and($transfer->override_reason)->toBe('Alex paid the cleaner')
        ->and($transfer->received_at)->not->toBeNull()
        ->and($month->status->value)->toBe('open')
        ->and($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();
});

it('fits a month with four people', function (): void {
    $household = $this->member->household;
    $kim = User::factory()->inHousehold($household)->create(['name' => 'Kim']);
    MemberIncome::factory()->for($kim)->create(['amount' => Money::of(2500000, 'SEK'), 'valid_from' => '2026-08-01']);
    $robin = User::factory()->inHousehold($household)->create(['name' => 'Robin']);
    $robin->contributions()->sole()->update(['kind' => ContributionKind::Fixed, 'amount_minor' => 150000]);
    resolve(MonthOpener::class)->open($household, CarbonImmutable::parse('2026-12-01'));

    $page = visit('/months/2026-12')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    // The page stays as wide as the phone; the table, with a column per person who shares, scrolls in its own box.
    $page->assertScript('window.innerWidth', 375)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->assertScript('document.querySelectorAll(\'[data-testid="transfer-row"]\').length', 3)
        ->assertScript('[...document.querySelectorAll(\'[data-testid="sharer-column"]\')].map((column) => column.innerText).join("|")', 'Sam|Alex With A Remarkably Long Name That Should Wrap|Kim')
        ->assertScript('(() => { const box = document.querySelector("table").closest(".overflow-x-auto"); return box.scrollWidth > box.clientWidth; })()');

    foreach (['/dashboard', '/months', '/forecast'] as $url) {
        $other = visit($url)->on()->mobile()->assertNoSmoke();
        $other->script(pageRenderedScript());
        $other->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
            ->assertScript('document.body.innerText.includes("Robin")');
    }
});
