<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use App\Utilities\UtilityReading;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;

/*
 * The forecast and history pages on a phone: nothing may push the page wider than the window (the forecast table
 * scrolls inside its own box, and a long value in the history wraps), and the horizon and the filters work.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-17","rates":{"SEK":11.5}}')]);

    $household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 10000]);
    $this->household = $household;
    $this->member = User::factory()->inHousehold($household)->create(['name' => 'Sam', 'locale' => 'en']);
    $partner = User::factory()->inHousehold($household)->create(['name' => 'Alex With A Remarkably Long Name That Should Wrap']);
    $household->update(['payer_id' => $this->member->id]);
    MemberIncome::factory()->for($this->member)->create(['amount' => Money::of(3640000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($partner)->create(['amount' => Money::of(2480000, 'SEK'), 'valid_from' => '2026-08-01']);

    $group = CostGroup::factory()->for($household)->create(['name' => 'Boende']);

    // The costs that make a planned month an estimate: a utility with readings, one without, and a foreign amount.
    $rent = CostItem::factory()->for($household)->for($group, 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($rent, 'item')->create(['amount_minor' => 784550, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);
    $power = CostItem::factory()->for($household)->for($group, 'group')->electricity()->create(['name' => 'El']);
    CostItemVersion::factory()->for($power, 'item')->create(['split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);
    UtilityReading::factory()->for($power, 'item')->create(['month' => '2026-11-01']);
    $water = CostItem::factory()->for($household)->for($group, 'group')->metered('m³')->create(['name' => 'Vatten']);
    CostItemVersion::factory()->for($water, 'item')->create(['split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);
    $netflix = CostItem::factory()->for($household)->for($group, 'group')->create(['name' => 'Netflix', 'currency' => 'EUR']);
    CostItemVersion::factory()->for($netflix, 'item')->create(['amount_minor' => 1299, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);

    // The audit trail: more than a page of entries, some of them with values far wider than a phone.
    $long = str_repeat('Avgiftentillbostadsrättsföreningen', 12);

    foreach (range(1, 60) as $step) {
        Audit::factory()->create([
            'household_id' => $household->id,
            'user_id' => $this->member->id,
            'channel' => $step % 10 === 0 ? 'mcp' : 'api',
            'tool' => $step % 10 === 0 ? 'homechecker_cost_item_versions_create_with_a_very_long_tool_name_that_has_to_wrap' : null,
            'call_id' => $step % 10 === 0 ? '3f0c6c0e-8d33-4b3e-9f5a-0d6f2d7c1a11' : null,
            'event' => 'updated',
            'auditable_type' => $step % 10 === 0 ? 'cost_item_version' : 'cost_item',
            'auditable_id' => $step,
            'old_values' => ['name' => $long, 'amount_minor' => 784550, 'currency' => 'SEK'],
            'new_values' => ['name' => $long.' ändrad', 'amount_minor' => 810000, 'currency' => 'SEK', 'note' => json_encode(['inputs' => $long])],
            'created_at' => Date::parse('2027-03-01 10:00:00')->addMinutes($step),
        ]);
    }

    $this->actingAs($this->member);
});

it('fits the forecast and history pages inside a phone screen', function (string $url): void {
    $page = visit($url)->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->assertScript('window.innerWidth', 375)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
})->with([
    'forecast of fourteen years' => '/forecast?months=168',
    'history' => '/history',
]);

it('keeps the forecast table inside its own scroll box', function (): void {
    $page = visit('/forecast?months=168')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->assertScript("document.querySelectorAll('[data-testid=\"forecast-table\"] tbody tr').length", 168)
        ->assertScript("(() => { const box = document.querySelector('[data-testid=\"forecast-table\"]'); return box.scrollWidth > box.clientWidth && getComputedStyle(box).overflowX === 'auto'; })()")
        // Every row says it is an estimate and why; the figures of a planned month are never left unexplained.
        ->assertScript("document.querySelectorAll('[data-testid=\"estimate-mark\"]').length", 168)
        ->assertScript("document.querySelector('[data-testid=\"estimate-footing\"]').textContent.includes('foreign currency')")
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
});

it('keeps a long audit value inside its entry and the entry inside the screen', function (): void {
    $page = visit('/history')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->assertScript("document.querySelectorAll('[data-audit]').length", 50)
        ->assertScript("[...document.querySelectorAll('[data-audit]')].every((entry) => { const box = entry.getBoundingClientRect(); return box.left >= 0 && box.right <= window.innerWidth; })")
        // Every changed column is shown, and nothing is cut short with an ellipsis.
        ->assertScript("document.querySelector('[data-audit]').textContent.includes('".str_repeat('Avgiftentillbostadsrättsföreningen', 12)." ändrad')")
        ->assertScript("[...document.querySelectorAll('[data-audit] *')].every((element) => getComputedStyle(element).textOverflow !== 'ellipsis')")
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
});

it('switches the forecast horizon in the browser', function (): void {
    $page = visit('/forecast')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->assertScript("document.querySelectorAll('[data-testid=\"forecast-table\"] tbody tr').length", 12);

    $page->click('[data-horizon="60"]');
    $page->script(waitUntilScript("document.querySelectorAll('[data-testid=\"forecast-table\"] tbody tr').length === 60"));

    $page->assertScript("window.location.search === '?months=60'")
        ->assertScript("document.querySelector('[data-horizon=\"60\"]').getAttribute('aria-pressed') === 'true'")
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
});

it('filters the history and pages through it in the browser', function (): void {
    $page = visit('/history')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    // The channel, chosen from the select.
    $page->click('#filter-channel');
    $page->script(waitUntilScript("document.querySelectorAll('[role=\"option\"]').length > 0"));
    $page->click('[role="option"]:has-text("MCP")');
    $page->script(waitUntilScript("document.querySelectorAll('[data-audit]').length === 6 && [...document.querySelectorAll('[data-audit]')].every((entry) => entry.dataset.channel === 'mcp')"));

    $page->assertScript("window.location.search === '?channel=mcp'")
        ->assertScript("document.querySelector('[data-testid=\"audit-tool\"]').textContent.includes('homechecker_cost_item_versions_create')")
        ->assertScript("!document.querySelector('[data-testid=\"next-page\"]')");

    // A record kind on top of it.
    $page->click('#filter-type');
    $page->script(waitUntilScript("document.querySelectorAll('[role=\"option\"]').length > 0"));
    $page->click('[role="option"]:has-text("Cost version")');
    $page->script(waitUntilScript("window.location.search.includes('auditable_type=cost_item_version')"));

    // A day with no entry leaves nothing to show, and says so.
    $page->type('#filter-from', '2027-04-01');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"no-entries\"]')"));

    $page->assertScript('document.documentElement.scrollWidth <= window.innerWidth');

    // Clearing them brings the whole trail back, newest first, with a page after it.
    $page->click('[data-testid="clear-filters"]');
    $page->script(waitUntilScript("document.querySelectorAll('[data-audit]').length === 50"));

    $page->assertScript("window.location.search === ''")
        ->assertScript("!document.querySelector('[data-testid=\"previous-page\"]') || document.querySelector('[data-testid=\"previous-page\"]').disabled");

    $first = $page->script("document.querySelector('[data-audit]').dataset.audit");

    $page->click('[data-testid="next-page"]');
    $page->script(waitUntilScript("window.location.search.includes('cursor=') && document.querySelectorAll('[data-audit]').length > 0 && document.querySelector('[data-audit]').dataset.audit !== '{$first}'"));

    // 60 entries and the ones the setup wrote: the second page holds the rest, and the way back is there.
    $page->assertScript("document.querySelector('[data-testid=\"previous-page\"]').disabled === false")
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
});

it('says whose record an entry is about in the browser', function (): void {
    $entry = ['household_id' => $this->household->id, 'user_id' => $this->member->id, 'channel' => 'web', 'old_values' => ['active' => true], 'new_values' => ['active' => false], 'created_at' => Date::parse('2027-03-02 10:00:00')];
    $contribution = $this->member->contributions()->firstOrFail();
    Audit::factory()->create([...$entry, 'event' => 'deactivated', 'auditable_type' => 'user', 'auditable_id' => $this->member->id]);
    Audit::factory()->create([...$entry, 'event' => 'updated', 'auditable_type' => 'member_contribution', 'auditable_id' => $contribution->id]);

    $page = visit('/history')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->assertScript("[...document.querySelectorAll('[data-testid=\"audit-about\"]')].map((about) => about.textContent.trim()).join('; ')", 'Sam, January 2000; Sam')
        ->assertSee('Deactivated')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
});
