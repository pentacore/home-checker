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
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A utility that is paid the month after it is used: a reading stays under the month its cost counts in, and the month
 * it was used is the one before. The setting only says what is shown; it moves no money.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 10000]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'sv']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3640000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2480000, 'SEK'), 'valid_from' => '2026-08-01']);

    $this->group = CostGroup::factory()->for($this->household)->create(['name' => 'El & vatten']);
    $this->electricity = CostItem::factory()->for($this->household)->for($this->group, 'group')->electricity()->create(['name' => 'El']);
    CostItemVersion::factory()->for($this->electricity, 'item')->create(['split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);
    $this->water = CostItem::factory()->for($this->household)->for($this->group, 'group')->metered()->create(['name' => 'Vatten']);
    CostItemVersion::factory()->for($this->water, 'item')->create(['split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);
    $this->rent = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Hyra']);
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 784550, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);

    $this->inputs = ['spot_ore' => '50.25', 'variable_ore' => '6.25', 'markup_ore' => '3.5', 'kwh' => '212.345', 'grid_fee_minor' => 21000];
});

/**
 * @return array<string, string>
 */
function usedBearer(User $user, string ...$abilities): array
{
    // The test app is reused between requests; forget the user the last token resolved to.
    resolve('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
}

/**
 * Every key called `used_month` taken out, at any depth: what is left must not follow the setting.
 */
function withoutUsedMonth(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    unset($value['used_month']);

    return array_map(withoutUsedMonth(...), $value);
}

it('is off until it is asked for, and can be set when a utility is made', function (): void {
    $create = fn (array $data) => $this->withHeaders(usedBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['cost_group_id' => $this->group->id, 'currency' => 'SEK', 'valid_from' => '2026-08-01', ...$data]);

    $create(['name' => 'Fjärrvärme', 'utility_kind' => 'electricity'])->assertCreated()->assertJsonPath('data.paid_month_after', false);
    $create(['name' => 'Gas', 'utility_kind' => 'metered', 'utility_unit' => 'm³', 'paid_month_after' => true])->assertCreated()->assertJsonPath('data.paid_month_after', true);
    // Saying no is fine for any cost.
    $create(['name' => 'Bredband', 'amount_minor' => 100, 'paid_month_after' => false])->assertCreated()->assertJsonPath('data.paid_month_after', false);

    // The column's default covers the costs there were, and the ones an older version of the app still adds.
    DB::table('cost_items')->insert(['household_id' => $this->household->id, 'cost_group_id' => $this->group->id, 'name' => 'Old', 'currency' => 'SEK', 'utility_kind' => 'electricity']);

    expect(CostItem::query()->where('name', 'Old')->sole()->paid_month_after)->toBeFalse()
        ->and(CostItem::query()->where('name', 'Gas')->sole()->paid_month_after)->toBeTrue();
});

it('is turned on and off for a utility and refused for any other cost', function (): void {
    $update = fn (CostItem $item, mixed $value) => $this->withHeaders(usedBearer($this->sam, 'update'))
        ->patchJson('/api/v1/cost-items/'.$item->id, ['paid_month_after' => $value]);

    $update($this->electricity, true)->assertOk()->assertJsonPath('data.paid_month_after', true);
    expect($this->electricity->fresh()?->paid_month_after)->toBeTrue();
    $update($this->electricity, false)->assertOk()->assertJsonPath('data.paid_month_after', false);

    $update($this->electricity, null)->assertUnprocessable()->assertJsonValidationErrors(['paid_month_after']);
    $update($this->electricity, 'maybe')->assertUnprocessable()->assertJsonValidationErrors(['paid_month_after']);

    $update($this->rent, false)->assertOk();

    foreach ([true, 1, '1'] as $yes) {
        $update($this->rent, $yes)
            ->assertUnprocessable()
            ->assertJsonPath('errors.paid_month_after.0', 'Only a utility can be paid the month after it is used.');
    }

    $this->withHeaders(usedBearer($this->sam, 'create'))
        ->postJson('/api/v1/cost-items', ['name' => 'Bil', 'cost_group_id' => $this->group->id, 'currency' => 'SEK', 'amount_minor' => 100, 'valid_from' => '2026-08-01', 'paid_month_after' => true])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['paid_month_after']);

    expect($this->rent->fresh()?->paid_month_after)->toBeFalse();
});

it('is refused by the database for a cost that is not a utility', function (): void {
    DB::table('cost_items')->where('id', $this->rent->id)->update(['paid_month_after' => true]);
})->throws(QueryException::class, 'cost_items_paid_month_after_is_utility');

it('says which month a reading was used in', function (): void {
    foreach (['2026-01-01', '2026-11-01'] as $month) {
        UtilityReading::factory()->for($this->electricity, 'item')->create(['month' => $month]);
    }

    $list = fn () => $this->withHeaders(usedBearer($this->sam, 'read'))->getJson('/api/v1/cost-items/'.$this->electricity->id.'/readings')->assertOk();

    expect($list()->json('data.*.used_month'))->toBe(['2026-11-01', '2026-01-01']);

    $this->electricity->update(['paid_month_after' => true]);

    // January's is December's use the year before; the month it counts in stays what it was.
    expect($list()->json('data.*.used_month'))->toBe(['2026-10-01', '2025-12-01'])
        ->and($list()->json('data.*.month'))->toBe(['2026-11-01', '2026-01-01']);
});

it('takes a reading once the month of use has begun', function (): void {
    $put = fn (CostItem $item, string $month) => $this->withHeaders(usedBearer($this->sam, 'update'))
        ->putJson('/api/v1/cost-items/'.$item->id.'/readings/'.$month, ['inputs' => $this->inputs]);

    $put($this->electricity, '2027-01')->assertUnprocessable()->assertJsonPath('errors.month.0', 'A reading cannot be for a month that has not begun.');

    $this->electricity->update(['paid_month_after' => true]);

    // The address holds the month the cost counts in: December's use is January's.
    $put($this->electricity, '2027-01')
        ->assertCreated()
        ->assertJsonPath('data.month', '2027-01-01')
        ->assertJsonPath('data.used_month', '2026-12-01');
    $put($this->electricity, '2027-02')
        ->assertUnprocessable()
        ->assertJsonPath('errors.month.0', 'What is paid in 2027-02 was used in 2027-01, which has not begun.');

    expect($this->electricity->readings()->count())->toBe(1);
});

it('names the month a use is paid in when that month is closed', function (): void {
    $this->electricity->update(['paid_month_after' => true]);
    UtilityReading::factory()->for($this->electricity, 'item')->create(['month' => '2026-11-01']);
    UtilityReading::factory()->for($this->water, 'item')->create(['month' => '2026-11-01']);
    $headers = usedBearer($this->sam, 'create', 'update');
    $this->withHeaders($headers)->postJson('/api/v1/months', ['month' => '2026-11'])->assertCreated();
    $this->withHeaders($headers)->postJson('/api/v1/months/2026-11/close')->assertOk();

    // October's use is paid in November, which is closed; November's in December, which is not.
    $this->withHeaders($headers)
        ->putJson('/api/v1/cost-items/'.$this->electricity->id.'/readings/2026-11', ['inputs' => $this->inputs])
        ->assertConflict()
        ->assertExactJson(['message' => 'The month 2026-11 is closed. Reopen it before changing it.']);
    $this->withHeaders($headers)
        ->putJson('/api/v1/cost-items/'.$this->electricity->id.'/readings/2026-12', ['inputs' => $this->inputs])
        ->assertCreated();
});

it('keeps a reading for next month until that month is opened, and plans with it', function (string $how, bool $turnedOff): void {
    $this->electricity->update(['paid_month_after' => true]);
    UtilityReading::factory()->for($this->electricity, 'item')->totalling(100000)->create(['month' => '2026-12-01']);
    $this->withHeaders(usedBearer($this->sam, 'create'))->postJson('/api/v1/months', ['month' => '2026-12'])->assertCreated();

    $this->withHeaders(usedBearer($this->sam, 'update'))
        ->putJson('/api/v1/cost-items/'.$this->electricity->id.'/readings/2027-01', ['inputs' => $this->inputs])
        ->assertCreated()
        ->assertJsonPath('data.total.minor', 36900);

    $lineOf = fn (string $month): array => collect($this->withHeaders(usedBearer($this->sam, 'read'))->getJson('/api/v1/months/'.$month)->assertOk()->json('data.lines'))->firstWhere('name', 'El');

    // December keeps its own reading. January is planned with the new one, and February is estimated from both.
    expect($lineOf('2026-12')['actual']['minor'])->toBe(100000)
        ->and($lineOf('2027-01'))->toMatchArray(['basis' => 'rule', 'planned' => ['minor' => 36900, 'currency' => 'SEK'], 'used_month' => '2026-12-01']);

    $forecast = $this->withHeaders(usedBearer($this->sam, 'read'))->getJson('/api/v1/forecast?months=3')->assertOk()->json('data');

    expect(array_column($forecast, 'month'))->toBe(['2026-12', '2027-01', '2027-02'])
        ->and(array_map(fn (array $month): int => $month['totals']['total']['minor'], $forecast))->toBe([784550 + 100000, 784550 + 36900, 784550 + 68450]);

    if ($turnedOff) {
        $this->electricity->refresh()->update(['paid_month_after' => false]);
    }

    $this->travelTo('2027-01-01 04:00:00');

    if ($how === 'by hand') {
        $this->withHeaders(usedBearer($this->sam, 'create'))->postJson('/api/v1/months', ['month' => '2027-01'])->assertCreated();
    } else {
        $this->artisan('homechecker:open-months')->assertSuccessful();
    }

    expect($lineOf('2027-01'))->toMatchArray([
        'actual' => ['minor' => 36900, 'currency' => 'SEK'],
        'base' => ['minor' => 36900, 'currency' => 'SEK'],
        'used_month' => $turnedOff ? '2027-01-01' : '2026-12-01',
    ]);
})->with(['by hand', 'by the nightly job'])->with(['still on' => false, 'turned off since' => true]);

it('says on the lines of a month which month a utility was used in', function (): void {
    UtilityReading::factory()->for($this->electricity, 'item')->create(['month' => '2026-12-01']);
    $this->electricity->update(['paid_month_after' => true]);

    $used = fn (): array => collect($this->withHeaders(usedBearer($this->sam, 'read'))->getJson('/api/v1/months/2026-12')->assertOk()->json('data.lines'))
        ->pluck('used_month', 'name')->sortKeys()->all();
    $expected = ['El' => '2026-11-01', 'Hyra' => null, 'Vatten' => '2026-12-01'];

    // The same while the month is only planned and when it is stored.
    expect($used())->toBe($expected);

    $this->withHeaders(usedBearer($this->sam, 'create'))->postJson('/api/v1/months', ['month' => '2026-12'])->assertCreated();

    expect($used())->toBe($expected);
});

it('shows both months on the utilities page and estimates the first month without a reading', function (): void {
    $this->electricity->update(['paid_month_after' => true]);
    UtilityReading::factory()->for($this->electricity, 'item')->totalling(100000)->create(['month' => '2026-11-01']);

    $page = fn (string $month, string $used, int $amount) => $this->actingAs($this->sam)->get('/utilities')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
        ->where('items.0.paid_month_after', true)
        ->where('items.1.paid_month_after', false)
        ->where('estimates.0', ['item_id' => $this->electricity->id, 'month' => $month, 'used_month' => $used, 'amount' => ['minor' => $amount, 'currency' => 'SEK']])
        ->where('estimates.1.month', '2026-12')
        ->where('estimates.1.used_month', '2026-12'));

    $page('2026-12', '2026-11', 100000);

    // This month's and next month's are both read: December's use was entered in December.
    UtilityReading::factory()->for($this->electricity, 'item')->totalling(200000)->create(['month' => '2026-12-01']);
    UtilityReading::factory()->for($this->electricity, 'item')->totalling(300000)->create(['month' => '2027-01-01']);

    $page('2027-02', '2027-01', 200000);
});

it('changes no amount, transfer, estimate or closed month when it is turned on and off', function (): void {
    $api = fn (string $method, string $uri, array $data = []) => $this->withHeaders(usedBearer($this->sam, 'read', 'create', 'update'))->json($method, '/api/v1/'.$uri, $data);

    // August to November are read, opened and closed; December is open on estimates and the months after it are planned.
    foreach (['2026-08' => '150.5', '2026-09' => '212.345', '2026-10' => '310', '2026-11' => '455.25'] as $month => $kwh) {
        $api('PUT', 'cost-items/'.$this->electricity->id.'/readings/'.$month, ['inputs' => [...$this->inputs, 'kwh' => $kwh]])->assertCreated();
        $api('PUT', 'cost-items/'.$this->water->id.'/readings/'.$month, ['inputs' => ['unit_price_minor' => 10960, 'quantity' => '12.5']])->assertCreated();
        $api('POST', 'months', ['month' => $month])->assertCreated();
        $api('POST', 'months/'.$month.'/close')->assertOk();
    }

    $api('PATCH', 'months/2026-10/transfers/'.$this->alex->id, ['received' => true])->assertOk();
    $api('POST', 'months', ['month' => '2026-12'])->assertCreated();

    $snapshot = function () use ($api): array {
        $figures = [];

        foreach ([
            'months', 'months/2026-08', 'months/2026-09', 'months/2026-10', 'months/2026-11', 'months/2026-12', 'months/2027-01', 'forecast?months=24',
            'statistics/overview', 'statistics/items', 'statistics/changes?since=2026-08', 'statistics/year-over-year', 'statistics/utilities', 'statistics/utilities?from=2026-09&to=2026-10',
            'cost-items/'.$this->electricity->id.'/readings',
        ] as $uri) {
            $figures[$uri] = withoutUsedMonth($api('GET', $uri)->assertOk()->json());
        }

        $figures['estimates'] = withoutUsedMonth($this->actingAs($this->sam)->get('/utilities')->assertOk()->inertiaProps('estimates'));

        foreach (['cost_months', 'cost_month_members', 'cost_month_lines', 'cost_month_line_shares', 'cost_item_versions', 'utility_readings'] as $table) {
            $figures[$table] = DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $figures;
    };

    $before = $snapshot();

    // The figures are there to be changed.
    expect($before['months/2026-10']['data']['status'])->toBe('closed')
        ->and($before['months/2026-10']['data']['transfers'][0]['effective']['minor'])->toBeGreaterThan(0)
        ->and(collect($before['months/2026-12']['data']['lines'])->firstWhere('name', 'El'))->toMatchArray(['basis' => 'estimate'])
        ->and($before['statistics/utilities']['data']['items'])->toHaveCount(2)
        ->and($before['cost_month_line_shares'])->not->toBeEmpty();

    $audits = Audit::query()->count();
    $api('PATCH', 'cost-items/'.$this->electricity->id, ['paid_month_after' => true])->assertOk();
    $on = $snapshot();
    $api('PATCH', 'cost-items/'.$this->electricity->id, ['paid_month_after' => false])->assertOk();
    $off = $snapshot();

    expect($on)->toBe($before)
        ->and($off)->toBe($before)
        // The setting itself is all the trail tells of.
        ->and(Audit::query()->count())->toBe($audits + 2);

    $audit = Audit::query()->where('auditable_type', 'cost_item')->latest('id')->firstOrFail();

    expect($audit->old_values)->toBe(['paid_month_after' => true])
        ->and($audit->new_values)->toBe(['paid_month_after' => false]);
});
