<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Audit\AuditChannel;
use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\MonthOpener;
use App\Costs\SplitRule;
use App\Households\ContributionEditor;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use App\Utilities\UtilityReading;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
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
    $this->rent = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 784550, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger partner']);
    $this->otherHousehold->update(['payer_id' => $this->stranger->id]);
    $foreignGroup = CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Secret group']);
    $foreignItem = CostItem::factory()->for($this->otherHousehold)->for($foreignGroup, 'group')->create(['name' => 'Secret']);
    CostItemVersion::factory()->for($foreignItem, 'item')->create(['amount_minor' => 99999999, 'valid_from' => '2026-08-01']);
    $foreignMonth = CostMonth::factory()->for($this->otherHousehold)->create(['month' => '2026-12-01', 'payer_id' => $this->stranger->id]);
    CostMonthLine::factory()->for($foreignMonth, 'month')->create(['item_name' => 'Secret', 'planned_minor' => 99999999, 'base_minor' => 99999999]);
});

/**
 * An audit entry of a household at a fixed time later than the setup's own rows, so it sorts above them.
 *
 * @param  array<string, mixed>  $attributes
 */
function pageAudit(Household $household, string $at, array $attributes = []): Audit
{
    return Audit::factory()->create([
        'household_id' => $household->id,
        'created_at' => Date::parse($at),
        ...$attributes,
    ]);
}

it('renders the forecast from the current month, twelve months by default', function (): void {
    $this->actingAs($this->sam)
        ->get('/forecast')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('forecast/Index')
            ->has('months', 12)
            ->where('months.0.month', '2026-12')
            ->where('months.0.status', 'planned')
            ->where('months.0.totals.total', ['minor' => 784550, 'currency' => 'SEK'])
            ->where('months.0.transfers.0.effective.currency', 'SEK')
            ->where('months.11.month', '2027-11')
            ->where('from', '2026-12')
            ->where('count', 12)
            ->where('horizons', [12, 24, 60, 168])
            ->where('estimates', [])
            ->where('problem', null));

    // A forecast stores nothing.
    expect(CostMonth::query()->where('household_id', $this->household->id)->count())->toBe(0);
});

it('renders each horizon the page offers', function (int $months): void {
    $this->actingAs($this->sam)
        ->get("/forecast?months={$months}")
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('forecast/Index')
            ->has('months', $months)
            ->where('count', $months)
            ->where('problem', null));
})->with([12, 24, 60, 168]);

it('ends the longest forecast fourteen years ahead', function (): void {
    $this->actingAs($this->sam)
        ->get('/forecast?months=168')
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('months.0.month', '2026-12')
            ->where('months.167.month', '2040-11'));
});

it('limits the forecast length to the allowed choices', function (string $query): void {
    // The API takes 1 to 240 months; the page offers four choices and falls back to the default for any other.
    $this->actingAs($this->sam)
        ->get("/forecast{$query}")
        ->assertRedirect('/forecast');

    $this->actingAs($this->sam)
        ->followingRedirects()
        ->get("/forecast{$query}")
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('months', 12)
            ->where('count', 12));
})->with([
    'between two choices' => '?months=13',
    'above the API limit' => '?months=241',
    'a number the API would take' => '?months=240',
    'zero' => '?months=0',
    'text' => '?months=abc',
    'a list' => '?months[]=12',
]);

it('marks the planned months that rest on estimates', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-17","rates":{"SEK":11.5}}')]);

    $power = CostItem::factory()->for($this->household)->for($this->housing, 'group')->electricity()->create(['name' => 'El']);
    CostItemVersion::factory()->for($power, 'item')->create(['split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);
    UtilityReading::factory()->for($power, 'item')->create(['month' => '2026-11-01']);

    $water = CostItem::factory()->for($this->household)->for($this->housing, 'group')->metered('m³')->create(['name' => 'Vatten']);
    CostItemVersion::factory()->for($water, 'item')->create(['split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);

    $netflix = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Netflix', 'currency' => 'EUR']);
    CostItemVersion::factory()->for($netflix, 'item')->create(['amount_minor' => 1299, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);

    $this->actingAs($this->sam)
        ->get('/forecast')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('months', 12)
            ->has('estimates', 12)
            // The electricity is estimated from its reading, the water has none to go on and counts nothing, and the
            // subscription is converted at today's rate.
            ->where('estimates.0', ['month' => '2026-12', 'estimated' => 1, 'no_data' => 1, 'foreign' => 1])
            ->where('estimates.11.month', '2027-11')
            ->where('problem', null));
});

it('shows a month the household has opened as it is stored and does not mark it', function (): void {
    $december = CostMonth::factory()->for($this->household)->participant([
        'override_minor' => 322000,
        'override_reason' => 'The sheet used 39 %',
    ])->create(['month' => '2026-12-01']);
    CostMonthLine::factory()->for($december, 'month')->forItem($this->rent)->create(['planned_minor' => 810000, 'base_minor' => 810000, 'sort_order' => 1]);
    CostMonthLine::factory()->for($december, 'month')->create(['item_name' => 'Netflix', 'currency' => 'EUR', 'planned_minor' => 1299, 'base_minor' => null, 'sort_order' => 2]);

    $this->actingAs($this->sam)
        ->get('/forecast')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('months.0.month', '2026-12')
            ->where('months.0.status', 'open')
            ->where('months.0.totals.total.minor', 810000)
            ->where('months.0.totals.pending_conversions', 1)
            ->where('months.0.transfers.0.override_reason', 'The sheet used 39 %')
            ->where('months.1.status', 'planned')
            ->where('estimates', []));
});

it('plans only the households own forecast', function (): void {
    $this->actingAs($this->sam)
        ->get('/forecast')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('months.0.status', 'planned')
            ->where('months.0.totals.total.minor', 784550))
        ->assertDontSee('Secret')
        ->assertDontSee('99999999');
});

it('says why the forecast is empty when the household cannot be planned', function (): void {
    $this->household->update(['payer_id' => null]);

    $this->actingAs($this->sam)
        ->get('/forecast')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('months', [])
            ->where('estimates', [])
            ->where('problem', 'The household has no payer. Choose who pays the bills in the household settings before planning a month.'));
});

it('answers the forecast from the same figures as the API', function (): void {
    $api = $this->actingAs($this->sam)->getJson('/api/v1/forecast?months=24');
    // A session user may read the API from the browser; the page must hold the very same months.
    $page = $this->actingAs($this->sam)->get('/forecast?months=24')->assertOk()->inertiaProps('months');

    expect($page)->toBe($api->json('data'));
});

it('requires a signed in member for the forecast and the history', function (string $url): void {
    $this->get($url)->assertRedirect('/login');
})->with(['/forecast', '/history']);

it('offers no way to write through the forecast and history pages', function (string $url): void {
    $this->actingAs($this->sam);

    foreach (['post', 'put', 'patch', 'delete'] as $method) {
        $this->{$method}($url)->assertStatus(405);
    }
})->with(['/forecast', '/history']);

it('renders the history newest first with every channel', function (): void {
    $token = $this->sam->createToken('Reports', ['read'])->accessToken;

    pageAudit($this->household, '2027-01-01 10:00:00', ['channel' => AuditChannel::Web->value, 'user_id' => $this->sam->id, 'event' => 'created', 'auditable_type' => 'cost_item', 'auditable_id' => 5, 'new_values' => ['name' => 'Avgift']]);
    pageAudit($this->household, '2027-01-02 10:00:00', ['channel' => AuditChannel::Api->value, 'user_id' => $this->alex->id, 'token_id' => $token->id, 'event' => 'updated', 'auditable_type' => 'cost_item_version', 'auditable_id' => 6, 'old_values' => ['amount_minor' => 784550, 'currency' => 'SEK'], 'new_values' => ['amount_minor' => 810000, 'currency' => 'SEK']]);
    pageAudit($this->household, '2027-01-03 10:00:00', ['channel' => AuditChannel::Mcp->value, 'user_id' => $this->sam->id, 'token_id' => $token->id, 'tool' => 'homechecker_months_close', 'call_id' => '3f0c6c0e-8d33-4b3e-9f5a-0d6f2d7c1a11', 'event' => 'updated', 'auditable_type' => 'cost_month']);
    pageAudit($this->household, '2027-01-04 10:00:00', ['channel' => AuditChannel::Cli->value, 'user_id' => null, 'event' => 'deleted', 'auditable_type' => 'cost_group']);

    $this->actingAs($this->sam)
        ->get('/history')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('history/Index')
            ->where('audits.data.0.channel', 'cli')
            ->where('audits.data.0.event', 'deleted')
            ->where('audits.data.1.channel', 'mcp')
            ->where('audits.data.1.tool', 'homechecker_months_close')
            ->where('audits.data.1.call_id', '3f0c6c0e-8d33-4b3e-9f5a-0d6f2d7c1a11')
            ->where('audits.data.2.channel', 'api')
            ->where('audits.data.2.old_values.amount_minor', 784550)
            ->where('audits.data.2.new_values.amount_minor', 810000)
            ->where('audits.data.3.channel', 'web')
            ->where('audits.data.3.new_values.name', 'Avgift')
            ->where('audits.meta.next_cursor', null)
            ->where('audits.meta.prev_cursor', null)
            ->where('filters', ['auditable_type' => null, 'auditable_id' => null, 'channel' => null, 'from' => null, 'to' => null])
            ->where('channels', ['web', 'api', 'mcp', 'cli'])
            ->where('baseCurrency', 'SEK')
            ->where('members', [['id' => $this->sam->id, 'name' => 'Sam'], ['id' => $this->alex->id, 'name' => 'Alex']])
            ->where('tokens', [['id' => $token->id, 'name' => 'Reports']])
            ->where('types', fn ($types): bool => collect($types)->contains('cost_item') && collect($types)->contains('cost_group') && collect($types)->sort()->values()->all() === collect($types)->all()));
});

it('filters the history by record, channel and day', function (): void {
    // Record kinds of their own, so the audit rows the setup writes never take part.
    pageAudit($this->household, '2027-01-01 10:00:00', ['channel' => 'web', 'auditable_type' => 'widget_a', 'auditable_id' => 5]);
    pageAudit($this->household, '2027-01-02 10:00:00', ['channel' => 'api', 'auditable_type' => 'widget_a', 'auditable_id' => 6]);
    pageAudit($this->household, '2027-01-03 10:00:00', ['channel' => 'api', 'auditable_type' => 'widget_b', 'auditable_id' => 7]);
    pageAudit($this->household, '2027-01-04 10:00:00', ['channel' => 'mcp', 'auditable_type' => 'widget_b', 'auditable_id' => 7]);

    $ids = fn (string $query): array => collect($this->actingAs($this->sam)->get("/history{$query}")->assertOk()->inertiaProps('audits.data'))
        ->map(fn (array $entry): string => $entry['auditable_type'].'#'.$entry['auditable_id'].'/'.$entry['channel'])
        ->all();

    expect($ids('?auditable_type=widget_a'))->toBe(['widget_a#6/api', 'widget_a#5/web'])
        ->and($ids('?channel=mcp'))->toBe(['widget_b#7/mcp'])
        ->and($ids('?auditable_type=widget_b&channel=api'))->toBe(['widget_b#7/api'])
        ->and($ids('?auditable_type=widget_b&auditable_id=7'))->toBe(['widget_b#7/mcp', 'widget_b#7/api'])
        // The days are included at both ends.
        ->and($ids('?from=2027-01-02&to=2027-01-03'))->toBe(['widget_b#7/api', 'widget_a#6/api'])
        ->and($ids('?from=2027-01-04'))->toBe(['widget_b#7/mcp'])
        ->and($ids('?to=2026-12-31&auditable_type=widget_a'))->toBe([])
        ->and($ids('?auditable_type=widget_c'))->toBe([]);

    $this->actingAs($this->sam)
        ->get('/history?channel=api&auditable_type=widget_a&from=2027-01-01&to=2027-01-31')
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('filters', ['auditable_type' => 'widget_a', 'auditable_id' => null, 'channel' => 'api', 'from' => '2027-01-01', 'to' => '2027-01-31']));
});

it('drops a filter the API would refuse and keeps the others', function (string $query, string $kept): void {
    $this->actingAs($this->sam)
        ->get("/history{$query}")
        ->assertRedirect($kept);
})->with([
    'an unknown channel' => ['?channel=fax&auditable_type=cost_item', '/history?auditable_type=cost_item'],
    'a day that is no date' => ['?from=yesterday&channel=api', '/history?channel=api'],
    'an end before the start' => ['?from=2027-02-01&to=2027-01-01', '/history?from=2027-02-01'],
    'a record kind with capitals' => ['?auditable_type=Cost_Item', '/history'],
    'an id that is no number' => ['?auditable_id=abc', '/history'],
]);

it('pages the history fifty entries at a time with a cursor', function (): void {
    foreach (range(1, 51) as $minute) {
        pageAudit($this->household, '2027-02-01 10:'.mb_str_pad((string) $minute, 2, '0', STR_PAD_LEFT).':00', ['auditable_id' => $minute]);
    }

    $first = $this->actingAs($this->sam)->get('/history')->assertOk()->inertiaProps('audits');

    expect($first['data'])->toHaveCount(50)
        ->and($first['data'][0]['auditable_id'])->toBe(51)
        ->and($first['meta']['next_cursor'])->not->toBeNull()
        ->and($first['meta']['prev_cursor'])->toBeNull();

    $second = $this->actingAs($this->sam)->get('/history?cursor='.urlencode($first['meta']['next_cursor']))->assertOk()->inertiaProps('audits');

    // The second page holds the oldest entry of the 51 and the setup's own audit rows, never an entry twice.
    $secondIds = collect($second['data'])->pluck('id');
    $firstIds = collect($first['data'])->pluck('id');

    expect($second['data'][0]['auditable_id'])->toBe(1)
        ->and($secondIds->intersect($firstIds))->toBeEmpty()
        ->and($second['meta']['prev_cursor'])->not->toBeNull();
});

it('shows only the households history', function (): void {
    pageAudit($this->household, '2027-01-02 10:00:00', ['auditable_type' => 'cost_item', 'auditable_id' => 5]);
    $foreign = pageAudit($this->otherHousehold, '2027-01-03 10:00:00', ['auditable_type' => 'widget_secret', 'auditable_id' => 9, 'user_id' => $this->stranger->id, 'new_values' => ['name' => 'Secret group']]);
    $strangerToken = $this->stranger->createToken('Foreign', ['read'])->accessToken;
    pageAudit($this->otherHousehold, '2027-01-04 10:00:00', ['token_id' => $strangerToken->id]);

    $this->actingAs($this->sam)
        ->get('/history')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('audits.data', fn ($entries) => collect($entries)->pluck('id')->doesntContain($foreign->id))
            ->where('types', fn ($types): bool => collect($types)->doesntContain('widget_secret'))
            ->where('tokens', [])
            ->where('members', fn ($members) => collect($members)->pluck('name')->doesntContain('Stranger')))
        ->assertDontSee('Secret group')
        ->assertDontSee('Foreign');

    // A filter does not reach over to the other household either.
    $this->actingAs($this->sam)
        ->get('/history?auditable_type=widget_secret')
        ->assertInertia(fn (Assert $page): Assert => $page->where('audits.data', []));
});

it('leaves a member outside any household without a page', function (string $url): void {
    $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
})->with(['/forecast', '/history']);

it('says whose transfer or contribution an entry is about, and for which month', function (): void {
    $this->actingAs($this->sam);
    $editor = resolve(ContributionEditor::class);
    $month = resolve(MonthOpener::class)->open($this->household->fresh(), CarbonImmutable::parse('2026-12-01'));
    $transfer = $month->participants()->where('user_id', $this->alex->id)->sole();
    // The entry of an update names only the columns that changed.
    $transfer->update(['override_minor' => 100, 'override_reason' => 'Paid in cash']);

    $gone = $editor->set($this->alex, CarbonImmutable::parse('2027-03-01'), ContributionKind::Fixed, Money::of(1000, 'SEK'));
    $editor->set($this->alex, CarbonImmutable::parse('2027-03-01'), ContributionKind::Fixed, Money::of(2000, 'SEK'));
    $editor->remove($gone);

    $subjects = collect($this->get('/history')->assertOk()->inertiaProps('subjects'));
    $of = fn (string $type, int $id): ?array => $subjects->first(fn (array $subject): bool => $subject['type'] === $type && $subject['id'] === $id);

    expect($of('cost_month_member', $transfer->id))->toBe(['type' => 'cost_month_member', 'id' => $transfer->id, 'member_id' => $this->alex->id, 'month' => '2026-12'])
        ->and($of('member_contribution', $gone->id))->toBe(['type' => 'member_contribution', 'id' => $gone->id, 'member_id' => $this->alex->id, 'month' => '2027-03'])
        // Only the two kinds, each record once.
        ->and($subjects->pluck('type')->unique()->sort()->values()->all())->toBe(['cost_month_member', 'member_contribution'])
        ->and($subjects->unique(fn (array $subject): string => $subject['type'].$subject['id'])->count())->toBe($subjects->count());
});
