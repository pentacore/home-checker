<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\LineSource;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 10000]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'sv']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3640000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2480000, 'SEK'), 'valid_from' => '2026-08-01']);

    $this->housing = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $this->media = CostGroup::factory()->for($this->household)->create(['name' => 'Media']);
    $this->rent = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 784550, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);
    $this->broadband = CostItem::factory()->for($this->household)->for($this->media, 'group')->create(['name' => 'Bredband']);
    CostItemVersion::factory()->for($this->broadband, 'item')->create(['amount_minor' => 39900, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger partner']);
    $this->otherHousehold->update(['payer_id' => $this->stranger->id]);
    CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Secret group']);
    $foreignMonth = CostMonth::factory()->for($this->otherHousehold)->create(['month' => '2026-11-01', 'payer_id' => $this->stranger->id]);
    CostMonthLine::factory()->for($foreignMonth, 'month')->create(['item_name' => 'Secret', 'planned_minor' => 99999999, 'base_minor' => 99999999]);
});

/**
 * A closed November with its frozen figures and a transfer set by hand, and the rent and a one-off present as lines.
 */
function closedNovemberPage(): CostMonth
{
    $household = Household::query()->where('name', 'Home')->firstOrFail();
    $month = CostMonth::factory()->for($household)->closed()->participant([
        'calculated_minor' => 340000,
        'override_minor' => 322000,
        'override_reason' => 'The sheet used 39 %',
    ])->create(['month' => '2026-11-01', 'shared_total_minor' => 824450]);
    $rent = CostItem::query()->where('name', 'Avgift')->firstOrFail();
    CostMonthLine::factory()->for($month, 'month')->forItem($rent)->frozen('0.4052287582', 317923)->create(['planned_minor' => 784550, 'base_minor' => 784550, 'sort_order' => 1]);
    CostMonthLine::factory()->for($month, 'month')->frozen('0.5000000000', 19950)->create(['item_name' => 'Present', 'source' => LineSource::Manual, 'planned_minor' => 39900, 'actual_minor' => 39900, 'base_minor' => 39900, 'split_rule' => SplitRule::Equal, 'sort_order' => 2]);

    return $month;
}

it('renders the dashboard with the current month', function (): void {
    closedNovemberPage();
    $december = CostMonth::factory()->for($this->household)->create(['month' => '2026-12-01']);
    CostMonthLine::factory()->for($december, 'month')->forItem($this->rent)->create(['planned_minor' => 784550, 'base_minor' => 784550, 'sort_order' => 1]);
    CostMonthLine::factory()->for($december, 'month')->create(['item_name' => 'Netflix', 'currency' => 'EUR', 'planned_minor' => 1299, 'base_minor' => null, 'sort_order' => 2]);

    $this->actingAs($this->sam)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('Dashboard')
            ->where('month.data.month', '2026-12')
            ->where('month.data.status', 'open')
            ->has('month.data.lines', 2)
            ->where('month.data.lines.0.group', 'Boende')
            ->where('month.data.totals.pending_conversions', 1)
            ->where('previous.data.month', '2026-11')
            ->where('previous.data.status', 'closed')
            ->where('previous.data.transfers.0.override_reason', 'The sheet used 39 %')
            ->missing('previous.data.lines')
            ->where('currentMonth', '2026-12')
            ->where('problem', null)
            ->where('members', [['id' => $this->sam->id, 'name' => 'Sam'], ['id' => $this->alex->id, 'name' => 'Alex']]));
});

it('renders a planned current month with an open action', function (): void {
    $this->actingAs($this->alex)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('Dashboard')
            ->where('month.data.month', '2026-12')
            ->where('month.data.status', 'planned')
            ->has('month.data.lines', 2)
            ->where('month.data.totals.total', ['minor' => 824450, 'currency' => 'SEK'])
            ->where('previous', null)
            ->where('currentMonth', '2026-12'));

    expect(CostMonth::query()->where('household_id', $this->household->id)->count())->toBe(0);
});

it('says why the dashboard has no month when the household cannot be planned', function (): void {
    $this->household->update(['payer_id' => null]);

    $this->actingAs($this->sam)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('Dashboard')
            ->where('month', null)
            ->where('problem', 'The household has no payer. Choose who pays the bills in the household settings before planning a month.'));
});

it('renders the dashboard for a member outside any household', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('Dashboard')
            ->where('month', null)
            ->where('previous', null)
            ->where('problem', null)
            ->where('members', []));
});

it('lists months', function (): void {
    closedNovemberPage();
    CostMonth::factory()->for($this->household)->create(['month' => '2026-12-01']);

    $response = $this->actingAs($this->sam)
        ->get('/months')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('months/Index')
            ->has('months', 2)
            ->where('months.0.month', '2026-12')
            ->where('months.0.status', 'open')
            ->missing('months.0.lines')
            ->where('months.1.month', '2026-11')
            ->where('months.1.status', 'closed')
            ->where('months.1.transfers.0.effective', ['minor' => 322000, 'currency' => 'SEK'])
            ->where('currentMonth', '2026-12')
            ->where('problem', null));

    expect($response->getContent())->not->toContain('99999999');
});

it('renders a month page with lines grouped', function (): void {
    closedNovemberPage();

    $response = $this->actingAs($this->sam)
        ->get('/months/2026-11')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('months/Show')
            ->where('monthKey', '2026-11')
            ->where('currentMonth', '2026-12')
            ->where('month.data.month', '2026-11')
            ->where('month.data.status', 'closed')
            ->has('month.data.lines', 2)
            ->where('month.data.lines.0.name', 'Avgift')
            ->where('month.data.lines.0.group', 'Boende')
            ->where('month.data.lines.1.name', 'Present')
            ->where('month.data.lines.1.group', 'Övrigt')
            ->where('month.data.transfers.0.override_reason', 'The sheet used 39 %')
            ->where('groups', [['id' => $this->housing->id, 'name' => 'Boende'], ['id' => $this->media->id, 'name' => 'Media']])
            ->where('problem', null));

    expect($response->getContent())->not->toContain('Secret');
});

it('renders a month that is not opened as planned', function (): void {
    $this->actingAs($this->sam)
        ->get('/months/2027-03')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('months/Show')
            ->where('monthKey', '2027-03')
            ->where('month.data.status', 'planned')
            ->has('month.data.lines', 2));
});

it('404s a month of another household or a malformed key', function (string $url): void {
    $this->actingAs($this->sam)->get($url)->assertNotFound();
})->with([
    'no month' => '/months/2026-13',
    'not a key' => '/months/december',
    'year zero' => '/months/0999-12',
    'more than 240 months ahead' => '/months/2047-01',
]);

it('shows the own month, never the month of another household with the same key', function (): void {
    $this->actingAs($this->sam)
        ->get('/months/2026-11')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('month.data.status', 'planned')
            ->where('month.data.lines.0.name', 'Avgift'));
});

it('404s the month pages for a member outside any household', function (string $url): void {
    $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
})->with(['/months', '/months/2026-12']);

it('requires authentication', function (string $url): void {
    $this->get($url)->assertRedirect('/login');
})->with(['/dashboard', '/months', '/months/2026-12']);

it('shows a month of several people with the names of everyone in the household, also who has left', function (): void {
    closedNovemberPage();
    $robin = User::factory()->inHousehold($this->household)->create(['name' => 'Robin']);
    $robin->contributions()->sole()->update(['kind' => ContributionKind::Fixed, 'amount_minor' => 150000]);
    $this->alex->forceFill(['deactivated_at' => now()])->save();
    $this->alex->contributions()->sole()->update(['kind' => ContributionKind::None]);

    $members = [['id' => $this->sam->id, 'name' => 'Sam'], ['id' => $this->alex->id, 'name' => 'Alex'], ['id' => $robin->id, 'name' => 'Robin']];

    foreach (['/dashboard', '/months', '/months/2026-11', '/forecast'] as $url) {
        $this->actingAs($this->sam)->get($url)->assertOk()
            ->assertInertia(fn (Assert $page): Assert => $page->where('problem', null)->where('members', $members));
    }

    $this->actingAs($this->sam)->get('/dashboard')
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('month.data.transfers', 1)
            ->where('month.data.transfers.0.member_id', $robin->id)
            ->where('month.data.transfers.0.kind', 'fixed')
            ->where('previous.data.transfers.0.member_id', $this->alex->id));
});

it('shows the pages of a person living alone', function (): void {
    $this->alex->contributions()->sole()->update(['kind' => ContributionKind::None]);

    $this->actingAs($this->sam)->get('/dashboard')->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->where('problem', null)->where('month.data.transfers', []));
    $this->actingAs($this->sam)->get('/months/2026-12')->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->where('problem', null)->where('month.data.transfers', [])->has('month.data.lines.0.shares', 1));
    $this->actingAs($this->sam)->get('/forecast')->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->where('problem', null)->where('months.0.transfers', []));
});
