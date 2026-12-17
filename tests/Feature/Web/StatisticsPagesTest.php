<?php

declare(strict_types=1);

use App\Households\Household;
use App\Models\User;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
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
            ->where('members', [
                ['id' => $this->sam->id, 'name' => 'Sam'],
                ['id' => $this->alex->id, 'name' => 'Alex'],
            ])
            ->missing('overview')
            ->loadDeferredProps(fn (Assert $reload): Assert => $reload
                ->has('overview.data.months', 12)
                ->where('overview.data.months.0.month', '2025-12')
                ->where('overview.data.months.11.month', '2026-11')
                ->where('overview.data.months.0.total', ['minor' => 1404550, 'currency' => 'SEK'])
                ->where('overview.data.months.0.groups.0.name', 'Boende')
                ->where('overview.data.months.0.payer_part', ['minor' => 799550, 'currency' => 'SEK'])
                ->where('overview.data.months.0.partner_part', ['minor' => 585000, 'currency' => 'SEK'])
                ->where('overview.data.totals.total', ['minor' => 12 * 1404550, 'currency' => 'SEK'])
                ->has('overview.data.totals.months', 12)));
});

it('loads only the requested tab', function (string $tab, string $prop, string $query): void {
    StatisticsFixtures::months($this->household, '2026-08', '2026-11');

    $others = array_diff(['overview', 'items', 'changes', 'yearOverYear', 'utilities', 'interest'], [$prop]);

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

it('shows only the households statistics', function (): void {
    StatisticsFixtures::months($this->household, '2026-08', '2026-11');

    foreach (['overview', 'items', 'utilities', 'year-over-year', 'interest'] as $tab) {
        $response = $this->actingAs($this->sam)->get('/statistics?tab='.$tab)->assertOk();
        $page = $response->viewData('page');

        // The stranger's months, group and amounts are nowhere in the page or in what it loads afterwards.
        expect(json_encode($page, JSON_THROW_ON_ERROR))->not->toContain('Secret')->not->toContain('Hidden')->not->toContain('99999999');
    }

    $this->actingAs($this->sam)
        ->get('/statistics')
        ->assertInertia(fn (Assert $page): Assert => $page->loadDeferredProps(fn (Assert $reload): Assert => $reload
            ->has('overview.data.months', 4)
            ->where('overview.data.totals.groups', fn ($groups): bool => collect($groups)->pluck('name')->sort()->values()->all() === ['Boende', 'Mat'])));

    // The other household sees its own month only.
    $this->actingAs(User::query()->where('name', 'Stranger')->firstOrFail())
        ->get('/statistics')
        ->assertInertia(fn (Assert $page): Assert => $page->loadDeferredProps(fn (Assert $reload): Assert => $reload
            ->has('overview.data.months', 1)
            ->where('overview.data.months.0.groups.0.name', 'Hidden')));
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
