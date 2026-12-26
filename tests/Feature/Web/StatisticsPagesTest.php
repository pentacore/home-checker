<?php

declare(strict_types=1);

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Households\Household;
use App\Models\User;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgageActual;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use App\Utilities\UtilityReading;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\StatisticsFixtures;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'base_currency' => 'SEK']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'sv']);
    $this->household->update(['payer_id' => $this->sam->id]);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other', 'base_currency' => 'SEK']);
    $stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger partner']);
    $this->otherHousehold->update(['payer_id' => $stranger->id]);
    StatisticsFixtures::month($this->otherHousehold, '2026-11', [['name' => 'Secret', 'group' => 'Hidden', 'base' => 99999999, 'partner' => 1]]);
});

it('renders the overview tab with the latest closed months', function (): void {
    // Fourteen closed months: the page shows the 12 latest.
    StatisticsFixtures::months($this->household, '2025-10', '2026-11');

    $this->actingAs($this->sam)
        ->get('/statistics')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('statistics/Index')
            ->where('tab', 'overview')
            ->where('from', '2025-12')
            ->where('to', '2026-11')
            ->where('hasClosedMonths', true)
            ->where('baseCurrency', 'SEK')
            ->missing('members')
            ->missing('overview')
            ->loadDeferredProps(fn (Assert $reload): Assert => $reload
                ->has('overview.data.months', 12)
                ->where('overview.data.months.0.month', '2025-12')
                ->where('overview.data.months.11.month', '2026-11')
                ->where('overview.data.months.0.total', ['minor' => 1404550, 'currency' => 'SEK'])
                ->where('overview.data.months.0.groups.0.name', 'Boende')
                ->where('overview.data.people', [
                    ['member_id' => $this->sam->id, 'name' => 'Sam'],
                    ['member_id' => $this->alex->id, 'name' => 'Alex'],
                ])
                ->where('overview.data.months.0.members.0.amount', ['minor' => 799550, 'currency' => 'SEK'])
                ->where('overview.data.months.0.members.1.amount', ['minor' => 585000, 'currency' => 'SEK'])
                ->where('overview.data.totals.total', ['minor' => 12 * 1404550, 'currency' => 'SEK'])
                ->has('overview.data.totals.months', 12)));
});

it('loads only the requested tab', function (string $tab, string $prop, string $query): void {
    StatisticsFixtures::months($this->household, '2026-08', '2026-11');

    $others = array_diff(['overview', 'categories', 'items', 'changes', 'yearOverYear', 'utilities', 'interest'], [$prop]);

    $this->actingAs($this->sam)
        ->get('/statistics?tab='.$tab.$query)
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('statistics/Index')
            ->where('tab', $tab)
            ->missing($prop)
            ->missingAll($others)
            ->loadDeferredProps(fn (Assert $reload): Assert => $reload
                ->has($prop.'.data')
                ->missingAll($others)));
})->with([
    'overview' => ['overview', 'overview', ''],
    'items' => ['items', 'items', ''],
    'changes' => ['changes', 'changes', '&since=2026-08'],
    'year over year' => ['year-over-year', 'yearOverYear', ''],
    'utilities' => ['utilities', 'utilities', ''],
    'interest' => ['interest', 'interest', ''],
    'categories' => ['categories', 'categories', ''],
]);

it('lists the items of the range with the groups to filter by', function (): void {
    StatisticsFixtures::months($this->household, '2026-08', '2026-11');

    $this->actingAs($this->sam)
        ->get('/statistics?tab=items&group=Mat')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('group', 'Mat')
            ->where('groups', ['Boende', 'Mat'])
            ->loadDeferredProps(fn (Assert $reload): Assert => $reload
                ->has('items.data.items', 1)
                ->where('items.data.items.0.name', 'Mat')
                ->where('items.data.total_items', 1)
                ->where('items.data.truncated', false)));
});

it('compares the latest closed month with the one picked for the changes', function (): void {
    StatisticsFixtures::months($this->household, '2026-08', '2026-11', raiseAfter: '2026-09');
    StatisticsFixtures::month($this->household, '2026-12', [['name' => 'Open', 'group' => 'Boende', 'base' => 1]], ['open' => true]);

    $this->actingAs($this->sam)
        ->get('/statistics?tab=changes&since=2026-09')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('since', '2026-09')
            // Only closed months can be picked, the latest first; the open December is not one.
            ->where('closedMonths', ['2026-11', '2026-10', '2026-09', '2026-08'])
            ->loadDeferredProps(fn (Assert $reload): Assert => $reload
                ->where('changes.data.since', '2026-09')
                ->where('changes.data.latest', '2026-11')
                ->where('changes.data.rows.0.name', 'Avgift')
                ->where('changes.data.rows.0.status', 'increased')
                ->where('changes.data.total_change', ['minor' => 100000, 'currency' => 'SEK'])));

    // With no month picked the comparison starts at the first month of the default range.
    $this->actingAs($this->sam)
        ->get('/statistics?tab=changes')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->where('since', '2026-08'));
});

it('compares a year with the one before it', function (): void {
    StatisticsFixtures::months($this->household, '2025-01', '2026-11');

    $this->actingAs($this->sam)
        ->get('/statistics?tab=year-over-year')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('year', 2026)
            ->where('years', [2026, 2025])
            ->loadDeferredProps(fn (Assert $reload): Assert => $reload
                ->where('yearOverYear.data.year', 2026)
                ->where('yearOverYear.data.previous_year', 2025)
                ->where('yearOverYear.data.months_compared', 11)));

    $this->actingAs($this->sam)
        ->get('/statistics?tab=year-over-year&year=2025')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('year', 2025)
            ->loadDeferredProps(fn (Assert $reload): Assert => $reload->where('yearOverYear.data.months_compared', 0)));
});

it('reads the interest over its own window, the 12 months either side of today', function (): void {
    $mortgage = Mortgage::factory()->for($this->household)->create(['name' => 'Bolånet']);
    $mortgage->ensureBaseline();

    $part = MortgagePart::factory()->for($mortgage, 'mortgage')->create(['name' => 'Rörligt', 'opening_month' => '2026-01-01', 'opening_balance_minor' => 100000000]);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-01-01', 'rate' => '4.0000', 'monthly_amortisation_minor' => 100000]);

    // No closed month at all: the interest does not read them.
    $this->actingAs($this->sam)
        ->get('/statistics?tab=interest')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('hasClosedMonths', false)
            ->where('from', '2025-12')
            ->where('to', '2027-12')
            ->loadDeferredProps(fn (Assert $reload): Assert => $reload
                ->has('interest.data.months', 24)
                ->where('interest.data.parts.0.name', 'Rörligt')));

    $this->actingAs($this->sam)
        ->get('/statistics?tab=interest&from=2026-06&to=2026-08')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('from', '2026-06')
            ->where('to', '2026-08')
            ->loadDeferredProps(fn (Assert $reload): Assert => $reload->has('interest.data.months', 3)));
});

it('renders an empty state without closed months', function (): void {
    StatisticsFixtures::month($this->household, '2026-11', [['name' => 'Open', 'group' => 'Boende', 'base' => 1]], ['open' => true]);

    foreach (['overview', 'items', 'utilities', 'year-over-year'] as $tab) {
        $this->actingAs($this->sam)
            ->get('/statistics?tab='.$tab)
            ->assertOk()
            ->assertInertia(fn (Assert $page): Assert => $page
                ->where('hasClosedMonths', false)
                ->where('from', null)
                ->where('to', null)
                ->where('closedMonths', [])
                ->loadDeferredProps(fn (Assert $reload): Assert => $reload->etc()));
    }

    $this->actingAs($this->sam)
        ->get('/statistics')
        ->assertInertia(fn (Assert $page): Assert => $page->loadDeferredProps(fn (Assert $reload): Assert => $reload
            ->where('overview.data.months', [])
            ->where('overview.data.totals.months', [])
            ->where('overview.data.totals.total', ['minor' => 0, 'currency' => 'SEK'])));

    $this->actingAs($this->sam)
        ->get('/statistics?tab=changes')
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('since', null)
            ->missing('changes')
            ->loadDeferredProps(fn (Assert $reload): Assert => $reload->where('changes', null)));
});

/**
 * The page the way the browser asks for it: the visit, then the deferred prop in a partial reload of the same page (what
 * `viewData('page')` never holds). Returns the visit's page and what the reload carried.
 *
 * @return array{page: array<string, mixed>, deferred: string}
 */
function statisticsPageWithDeferred(mixed $test, User $user, string $url, string $prop): array
{
    $page = $test->actingAs($user)->get($url)->assertOk()->viewData('page');

    $reload = $test->actingAs($user)->get($url, [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $page['version'],
        'X-Inertia-Partial-Component' => 'statistics/Index',
        'X-Inertia-Partial-Data' => $prop,
    ])->assertOk();

    return ['page' => $page, 'deferred' => (string) $reload->getContent()];
}

it('shows only the households statistics', function (): void {
    StatisticsFixtures::months($this->household, '2025-08', '2025-11');
    StatisticsFixtures::months($this->household, '2026-08', '2026-11');

    // The stranger has a utility with a reading, a mortgage with a part and a bank figure, and a closed month of its own.
    $group = CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Hidden']);
    $water = CostItem::factory()->for($this->otherHousehold)->for($group, 'group')->metered()->create(['name' => 'Secret water']);
    StatisticsFixtures::month($this->otherHousehold, '2026-08', [['name' => 'Secret water', 'group' => 'Hidden', 'base' => 77777777, 'item' => $water]]);
    UtilityReading::factory()->for($water, 'item')->create(['month' => '2026-08-01', 'total_minor' => 77777777]);
    $theirMortgage = Mortgage::factory()->for($this->otherHousehold)->create(['name' => 'Secret loan']);
    $theirPart = MortgagePart::factory()->for($theirMortgage, 'mortgage')->create(['name' => 'Secret part', 'opening_month' => '2026-01-01', 'opening_balance_minor' => 999000000]);
    MortgagePartTerm::factory()->for($theirPart, 'part')->create(['valid_from' => '2026-01-01', 'rate' => '5.0000', 'monthly_amortisation_minor' => 123456]);
    MortgageActual::factory()->for($theirPart, 'part')->create(['month' => '2026-08-01', 'interest_minor' => 4242424, 'amortisation_minor' => 5353535]);

    $tabs = [
        'overview' => ['/statistics', 'overview', 'Boende'],
        'items' => ['/statistics?tab=items', 'items', 'Avgift'],
        'changes' => ['/statistics?tab=changes&since=2026-08', 'changes', 'Avgift'],
        'year-over-year' => ['/statistics?tab=year-over-year&year=2026', 'yearOverYear', 'Boende'],
        'utilities' => ['/statistics?tab=utilities&from=2026-01&to=2026-12', 'utilities', null],
        'interest' => ['/statistics?tab=interest&from=2026-01&to=2026-12', 'interest', null],
    ];

    foreach ($tabs as $tab => [$url, $prop, $own]) {
        $loaded = statisticsPageWithDeferred($this, $this->sam, $url, $prop);
        $everything = json_encode($loaded['page'], JSON_THROW_ON_ERROR).$loaded['deferred'];

        // The stranger's months, group, items, mortgage and amounts are nowhere in the page or in what it loads afterwards.
        foreach (['Secret', 'Hidden', '99999999', '77777777', '4242424', '5353535', 'Stranger'] as $needle) {
            expect(str_contains($everything, $needle))->toBeFalse('The '.$tab.' tab leaked '.$needle);
        }

        // The reload is not an empty answer: it carries the household's own figures (utilities and interest have none here).
        expect($loaded['deferred'])->toContain('"'.$prop.'"')
            ->and($own === null || str_contains($loaded['deferred'], $own))->toBeTrue($tab.' carries no figure of its own');
    }

    // The same reload for the stranger does carry what the needles are, so the absence above is the scoping and not the search.
    foreach (['utilities' => ['/statistics?tab=utilities&from=2026-01&to=2026-12', 'Secret water'], 'interest' => ['/statistics?tab=interest&from=2026-01&to=2026-12', 'Secret part'], 'items' => ['/statistics?tab=items', 'Secret water']] as $tab => [$url, $needle]) {
        $theirs = statisticsPageWithDeferred($this, User::query()->where('name', 'Stranger')->firstOrFail(), $url, $tab);

        expect($theirs['deferred'])->toContain($needle);
    }

    $this->actingAs($this->sam)
        ->get('/statistics')
        ->assertInertia(fn (Assert $page): Assert => $page->loadDeferredProps(fn (Assert $reload): Assert => $reload
            ->has('overview.data.months', 8)
            ->where('overview.data.totals.groups', fn ($groups): bool => collect($groups)->pluck('name')->sort()->values()->all() === ['Boende', 'Mat'])));

    // The other household sees its own months only.
    $this->actingAs(User::query()->where('name', 'Stranger')->firstOrFail())
        ->get('/statistics')
        ->assertInertia(fn (Assert $page): Assert => $page->loadDeferredProps(fn (Assert $reload): Assert => $reload
            ->has('overview.data.months', 2)
            ->where('overview.data.months.0.groups.0.name', 'Hidden')
            ->where('overview.data.months.1.groups.0.name', 'Hidden')));
});

it('requires authentication', function (): void {
    $this->get('/statistics')->assertRedirect('/login');
});

it('falls back to the default instead of failing on a query the API would refuse', function (string $query, string $expected): void {
    StatisticsFixtures::months($this->household, '2026-08', '2026-11');

    // The parameter that fails is dropped by a redirect; the page it lands on works.
    $this->actingAs($this->sam)
        ->get('/statistics?'.$query)
        ->assertRedirect($expected);

    $this->actingAs($this->sam)->get($expected)->assertOk();
})->with([
    'an unknown tab' => ['tab=nonsense', '/statistics'],
    'a tab that is a list' => ['tab[]=items', '/statistics'],
    'a month that is not one' => ['tab=items&from=garbage', '/statistics?tab=items'],
    'a month out of range' => ['from=1800-01', '/statistics'],
    'a list for a month' => ['from[]=2026-08&to=2026-09', '/statistics?to=2026-09'],
    'a range that runs backwards' => ['from=2026-09&to=2026-08', '/statistics?from=2026-09'],
    'a group that is a list' => ['tab=items&group[]=Mat', '/statistics?tab=items'],
    'a year that is not a number' => ['tab=year-over-year&year=abc', '/statistics?tab=year-over-year'],
    'a since that is not a month' => ['tab=changes&since=2026-13', '/statistics?tab=changes'],
    'a since the household did not close' => ['tab=changes&since=2020-01', '/statistics?tab=changes'],
]);

it('drops an end that makes the range longer than 240 months', function (): void {
    StatisticsFixtures::months($this->household, '2026-08', '2026-11');

    $this->actingAs($this->sam)
        ->get('/statistics?from=2000-01&to=2026-11')
        ->assertRedirect('/statistics?from=2000-01');

    $this->actingAs($this->sam)
        ->get('/statistics?tab=interest&from=2000-01&to=2026-11')
        ->assertRedirect('/statistics?tab=interest&from=2000-01');
});

it('does not take a since that is only open or another households', function (): void {
    StatisticsFixtures::months($this->household, '2026-08', '2026-09');
    StatisticsFixtures::month($this->household, '2026-10', [['name' => 'Open', 'group' => 'Boende', 'base' => 1]], ['open' => true]);

    foreach (['2026-10', '2026-11'] as $since) {
        $this->actingAs($this->sam)
            ->get('/statistics?tab=changes&since='.$since)
            ->assertRedirect('/statistics?tab=changes');
    }
});

it('names the people who took part whatever the household looks like today, like the API', function (): void {
    StatisticsFixtures::months($this->household, '2026-10', '2026-11');
    $people = function (): array {
        $json = statisticsPageWithDeferred($this, $this->sam, '/statistics', 'overview')['deferred'];

        return array_column(json_decode($json, true, flags: JSON_THROW_ON_ERROR)['props']['overview']['data']['people'], 'name');
    };

    expect($people())->toBe(['Sam', 'Alex']);

    $this->household->update(['payer_id' => $this->alex->id]);
    expect($people())->toBe(['Alex', 'Sam']);

    // Someone who joined later took no part in these months.
    User::factory()->inHousehold($this->household)->create(['name' => 'Third']);
    expect($people())->toBe(['Alex', 'Sam']);
});

it('does not repeat the pickers lookups on the deferred reload of a tab', function (string $url, string $prop, string $lookup): void {
    StatisticsFixtures::months($this->household, '2025-08', '2026-11');

    $queries = function (callable $request): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $log = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return $log;
    };

    $visit = $queries(fn () => $this->actingAs($this->sam)->get($url)->assertOk());
    $page = $this->actingAs($this->sam)->get($url)->viewData('page');
    $reload = $queries(fn () => $this->actingAs($this->sam)->get($url, [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $page['version'],
        'X-Inertia-Partial-Component' => 'statistics/Index',
        'X-Inertia-Partial-Data' => $prop,
    ])->assertOk());

    // The full visit runs the lookup of the picker; the reload of the deferred prop does not, it reads only what the prop needs.
    expect(count(array_filter($visit, fn (string $sql): bool => str_contains($sql, $lookup))))->toBeGreaterThanOrEqual(1)
        ->and(count(array_filter($reload, fn (string $sql): bool => str_contains($sql, $lookup))))->toBe(0);
})->with([
    'items: the groups' => ['/statistics?tab=items', 'items', 'group_name" from'],
    'changes: the closed months' => ['/statistics?tab=changes&since=2026-08', 'changes', 'as month_key from'],
    'year over year: the years, when one is asked for' => ['/statistics?tab=year-over-year&year=2026', 'yearOverYear', 'as year_number'],
]);
