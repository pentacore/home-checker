<?php

declare(strict_types=1);

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Models\User;
use App\Utilities\UtilityReading;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'sv']);
    $this->household->update(['payer_id' => $this->sam->id]);

    $this->housing = CostGroup::factory()->for($this->household)->create(['name' => 'Boende', 'sort_order' => 1, 'default_split_rule' => SplitRule::IncomeShare]);
    $this->media = CostGroup::factory()->for($this->household)->create(['name' => 'Media', 'sort_order' => 2, 'default_split_rule' => SplitRule::Equal]);

    // The fee has a history: 7 845,50 from August, raised to 8 100 from November, and a rise booked for next March.
    $this->fee = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($this->fee, 'item')->create(['amount_minor' => 784550, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);
    CostItemVersion::factory()->for($this->fee, 'item')->create(['amount_minor' => 810000, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-11-01']);
    CostItemVersion::factory()->for($this->fee, 'item')->create(['amount_minor' => 830000, 'split_rule' => SplitRule::Equal, 'valid_from' => '2027-03-01']);

    // An item that ended in October.
    $this->cable = CostItem::factory()->for($this->household)->for($this->media, 'group')->create(['name' => 'Kabel-TV', 'last_month' => '2026-10-01']);
    CostItemVersion::factory()->for($this->cable, 'item')->create(['amount_minor' => 27900, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);

    $this->electricity = CostItem::factory()->for($this->household)->for($this->media, 'group')->electricity()->create(['name' => 'El']);
    CostItemVersion::factory()->for($this->electricity, 'item')->create(['split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);
    $this->water = CostItem::factory()->for($this->household)->for($this->media, 'group')->metered('m³')->create(['name' => 'Vatten']);
    CostItemVersion::factory()->for($this->water, 'item')->create(['split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $strangerGroup = CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Secret group']);
    $strangerItem = CostItem::factory()->for($this->otherHousehold)->for($strangerGroup, 'group')->electricity()->create(['name' => 'Secret power']);
    CostItemVersion::factory()->for($strangerItem, 'item')->create(['valid_from' => '2026-08-01']);
    UtilityReading::factory()->for($strangerItem, 'item')->create(['month' => '2026-11-01']);
});

it('renders groups, items and their version history', function (): void {
    $response = $this->actingAs($this->sam)
        ->get('/costs')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('costs/Index')
            ->where('currentMonth', '2026-12')
            ->where('baseCurrency', 'SEK')
            ->where('splitRules', ['income_share', 'equal'])
            ->has('groups', 2)
            ->where('groups.0.name', 'Boende')
            ->where('groups.0.default_split_rule', 'income_share')
            ->where('groups.1.name', 'Media')
            ->has('items', 4)
            ->where('items.0.name', 'Avgift')
            ->where('items.0.cost_group_id', $this->housing->id)
            // The version in force in December is the one from November; the one from March is still ahead.
            ->where('items.0.current.amount', ['minor' => 810000, 'currency' => 'SEK'])
            ->where('items.0.current.valid_from', '2026-11-01')
            ->where('items.0.current.split_rule', 'income_share')
            ->has('items.0.versions', 3)
            ->where('items.0.versions.0.valid_from', '2027-03-01')
            ->where('items.0.versions.0.split_rule', 'equal')
            ->where('items.0.versions.1.valid_from', '2026-11-01')
            ->where('items.0.versions.2.amount', ['minor' => 784550, 'currency' => 'SEK'])
            // An item that has ended has no version in force.
            ->where('items.1.name', 'El')
            ->where('items.1.utility_kind', 'electricity')
            ->where('items.1.current.amount', null)
            ->where('items.2.name', 'Kabel-TV')
            ->where('items.2.last_month', '2026-10-01')
            ->where('items.2.current', null)
            ->has('items.2.versions', 1)
            ->where('items.3.name', 'Vatten')
            ->where('items.3.utility_unit', 'm³'));

    expect($response->getContent())->not->toContain('Secret');
});

it('renders utilities with readings', function (): void {
    UtilityReading::factory()->for($this->electricity, 'item')->create(['month' => '2026-10-01']);
    UtilityReading::factory()->for($this->electricity, 'item')->create(['month' => '2026-11-01']);
    UtilityReading::factory()->for($this->water, 'item')->create(['month' => '2026-11-01']);
    CostMonth::factory()->for($this->household)->closed()->create(['month' => '2026-10-01']);
    CostMonth::factory()->for($this->household)->create(['month' => '2026-11-01']);

    $response = $this->actingAs($this->sam)
        ->get('/utilities')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('utilities/Index')
            ->where('currentMonth', '2026-12')
            ->has('items', 2)
            ->where('items.0.name', 'El')
            ->where('items.0.utility_kind', 'electricity')
            ->where('items.1.name', 'Vatten')
            ->where('items.1.utility_unit', 'm³')
            ->has('readings', 2)
            ->where('readings.0.item_id', $this->electricity->id)
            ->has('readings.0.readings', 2)
            ->where('readings.0.readings.0.month', '2026-11-01')
            ->where('readings.0.readings.0.inputs.kwh', '212.345')
            ->where('readings.0.readings.0.inputs.grid_fee_minor', 21000)
            ->where('readings.0.readings.1.month', '2026-10-01')
            ->where('readings.1.item_id', $this->water->id)
            ->where('readings.1.readings.0.inputs.quantity', '12.5')
            ->where('readings.1.readings.0.inputs.unit_price_minor', 10960)
            ->where('closedMonths', ['2026-10']));

    expect($response->getContent())->not->toContain('Secret');
});

it('estimates the first month without a reading from the last three readings', function (): void {
    foreach (['2026-08-01' => 100000, '2026-09-01' => 200000, '2026-10-01' => 300000, '2026-11-01' => 400000] as $month => $total) {
        UtilityReading::factory()->for($this->electricity, 'item')->totalling($total)->create(['month' => $month]);
    }

    $this->actingAs($this->sam)
        ->get('/utilities')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            // December has no reading yet: the average of September, October and November.
            ->where('estimates.0.item_id', $this->electricity->id)
            ->where('estimates.0.month', '2026-12')
            ->where('estimates.0.amount', ['minor' => 300000, 'currency' => 'SEK'])
            // Nothing to go on for the water.
            ->where('estimates.1.item_id', $this->water->id)
            ->where('estimates.1.month', '2026-12')
            ->where('estimates.1.amount', null));

    UtilityReading::factory()->for($this->electricity, 'item')->totalling(500000)->create(['month' => '2026-12-01']);

    $this->actingAs($this->sam)
        ->get('/utilities')
        ->assertInertia(fn (Assert $page): Assert => $page
            // December has its reading, so the next month without one is January: October, November and December.
            ->where('estimates.0.month', '2027-01')
            ->where('estimates.0.amount', ['minor' => 400000, 'currency' => 'SEK']));
});

it('scopes to the household', function (): void {
    $this->actingAs($this->stranger)
        ->get('/costs')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('groups', 1)
            ->where('groups.0.name', 'Secret group')
            ->has('items', 1)
            ->where('items.0.name', 'Secret power'));

    $this->actingAs($this->stranger)
        ->get('/utilities')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('items', 1)
            ->where('items.0.name', 'Secret power')
            ->has('readings.0.readings', 1));
});

it('404s the cost pages for a member outside any household', function (string $url): void {
    $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
})->with(['/costs', '/utilities']);

it('requires authentication', function (string $url): void {
    $this->get($url)->assertRedirect('/login');
})->with(['/costs', '/utilities']);
