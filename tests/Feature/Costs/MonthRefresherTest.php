<?php

declare(strict_types=1);

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\Events\CostRulesChanged;
use App\Costs\LineSource;
use App\Costs\MonthOpener;
use App\Costs\MonthRefresher;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'partner_rounding_minor' => 10000]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3800000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2100000, 'SEK'), 'valid_from' => '2026-08-01']);

    $this->housing = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $this->rent = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 784550, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);
    $this->broadband = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Bredband']);
    CostItemVersion::factory()->for($this->broadband, 'item')->create(['amount_minor' => 39900, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);
});

function refresherMonth(string $month = '2026-12'): CostMonth
{
    return resolve(MonthOpener::class)->open(Household::query()->firstOrFail(), CarbonImmutable::parse($month.'-01'));
}

/**
 * The stored lines of a month by item name.
 *
 * @return Collection<string, CostMonthLine>
 */
function refresherLines(CostMonth $month): Collection
{
    return CostMonthLine::query()->where('cost_month_id', $month->id)->get()->keyBy('item_name');
}

it('refreshes planned on lines without an actual', function (): void {
    $month = refresherMonth();

    // The rule change reaches the open month by itself: a new version from December.
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 800000, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-12-01']);

    $lines = refresherLines($month);

    expect($lines['Avgift']->planned_minor)->toBe(800000)
        ->and($lines['Avgift']->split_rule)->toBe(SplitRule::Equal)
        ->and($lines['Avgift']->base_minor)->toBe(800000)
        ->and($lines['Avgift']->actual_minor)->toBeNull()
        ->and($lines['Bredband']->planned_minor)->toBe(39900);
});

it('refreshes every open month at or after the changed month', function (): void {
    $october = refresherMonth('2026-10');
    $november = refresherMonth('2026-11');
    $december = refresherMonth('2026-12');

    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 800000, 'valid_from' => '2026-11-01']);

    expect(refresherLines($october)['Avgift']->planned_minor)->toBe(784550)
        ->and(refresherLines($november)['Avgift']->planned_minor)->toBe(800000)
        ->and(refresherLines($december)['Avgift']->planned_minor)->toBe(800000);
});

it('never touches a line that has an actual', function (): void {
    $month = refresherMonth();
    CostMonthLine::query()->where('cost_month_id', $month->id)->where('item_name', 'Avgift')->firstOrFail()->update(['actual_minor' => 810000, 'base_minor' => 810000]);
    $before = refresherLines($month)['Avgift']->getAttributes();

    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 800000, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-12-01']);
    CostItemVersion::factory()->for($this->broadband, 'item')->create(['amount_minor' => 41900, 'valid_from' => '2026-12-01']);

    $lines = refresherLines($month);

    expect($lines['Avgift']->getAttributes())->toBe($before)
        ->and($lines['Avgift']->planned_minor)->toBe(784550)
        ->and($lines['Avgift']->actual_minor)->toBe(810000)
        ->and($lines['Avgift']->split_rule)->toBe(SplitRule::IncomeShare)
        ->and($lines['Bredband']->planned_minor)->toBe(41900);
});

it('adds a line for a new item and removes an untouched line of an ended item', function (): void {
    $month = refresherMonth();
    $manual = CostMonthLine::factory()->for($month, 'month')->create(['item_name' => 'Present', 'source' => LineSource::Manual, 'planned_minor' => 50000, 'actual_minor' => 50000, 'base_minor' => 50000]);

    // A new item that is in force in December gets a line.
    $parking = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Parkering']);
    CostItemVersion::factory()->for($parking, 'item')->create(['amount_minor' => 60000, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-12-01']);

    $lines = refresherLines($month);

    expect($lines)->toHaveCount(4)
        ->and($lines['Parkering']->cost_item_id)->toBe($parking->id)
        ->and($lines['Parkering']->source)->toBe(LineSource::Rule)
        ->and($lines['Parkering']->planned_minor)->toBe(60000)
        ->and($lines['Parkering']->base_minor)->toBe(60000)
        ->and($lines['Parkering']->occurred_on->toDateString())->toBe('2026-12-01');

    // Bredband ends in November: its untouched December line goes. The manual line stays.
    $this->broadband->update(['last_month' => '2026-11-01']);

    $lines = refresherLines($month);

    expect($lines->keys()->sort()->values()->all())->toBe(['Avgift', 'Parkering', 'Present'])
        ->and($lines['Present']->is($manual))->toBeTrue();
});

it('keeps the line of an ended item when it has an actual', function (): void {
    $month = refresherMonth();
    refresherLines($month)['Bredband']->update(['actual_minor' => 39900]);

    $this->broadband->update(['last_month' => '2026-11-01']);

    expect(refresherLines($month))->toHaveCount(2)
        ->and(refresherLines($month)['Bredband']->actual_minor)->toBe(39900);
});

it('keeps the line of an ended item once a person has put a note, savings or a rate on it', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-01","rates":{"SEK":11.5}}')]);
    $month = refresherMonth();
    $netflix = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Netflix', 'currency' => 'EUR']);
    CostItemVersion::factory()->for($netflix, 'item')->create(['amount_minor' => 1299, 'valid_from' => '2026-08-01']);
    $loan = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Lån']);
    CostItemVersion::factory()->for($loan, 'item')->create(['amount_minor' => 1908600, 'valid_from' => '2026-08-01']);
    resolve(MonthRefresher::class)->refresh($month);

    refresherLines($month)['Bredband']->update(['note' => 'Cancelled mid-month']);
    refresherLines($month)['Lån']->update(['from_savings_minor' => 400000]);
    refresherLines($month)['Netflix']->update(['rate_overridden' => true, 'rate' => '10.00000000', 'base_minor' => 12990]);

    foreach ([$this->broadband, $netflix, $loan] as $item) {
        $item->update(['last_month' => '2026-11-01']);
    }

    // The untouched line of an ended item goes, and these three, which carry what someone typed, stay as they were.
    $lines = refresherLines($month);

    expect($lines->keys()->sort()->values()->all())->toBe(['Avgift', 'Bredband', 'Lån', 'Netflix'])
        ->and($lines['Bredband']->note)->toBe('Cancelled mid-month')
        ->and($lines['Lån']->from_savings_minor)->toBe(400000)
        ->and($lines['Netflix']->rate_overridden)->toBeTrue()
        ->and($lines['Netflix']->base_minor)->toBe(12990);

    // And one with nothing typed on it is untouched and goes.
    $untouched = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Parkering']);
    CostItemVersion::factory()->for($untouched, 'item')->create(['amount_minor' => 60000, 'valid_from' => '2026-08-01']);
    resolve(MonthRefresher::class)->refresh($month);
    expect(refresherLines($month))->toHaveKey('Parkering');
    $untouched->update(['last_month' => '2026-11-01']);

    expect(refresherLines($month))->not->toHaveKey('Parkering');
});

it('does not duplicate a line an item already has, whatever its source', function (): void {
    $month = refresherMonth();
    $line = refresherLines($month)['Bredband'];
    $line->update(['source' => LineSource::Import, 'actual_minor' => 40100, 'base_minor' => 40100]);

    resolve(MonthRefresher::class)->refresh($month);

    expect(CostMonthLine::query()->where('cost_month_id', $month->id)->where('cost_item_id', $this->broadband->id)->count())->toBe(1)
        ->and($line->fresh()->actual_minor)->toBe(40100);
});

it('never touches a closed month', function (): void {
    $month = CostMonth::factory()->for($this->household)->closed()->create(['month' => '2026-11-01', 'shared_total_minor' => 824450, 'calculated_transfer_minor' => 290000]);
    CostMonthLine::factory()->for($month, 'month')->forItem($this->rent)->create(['planned_minor' => 784550, 'base_minor' => 784550, 'partner_ratio' => '0.3559322034', 'partner_part_minor' => 279244]);
    CostMonthLine::factory()->for($month, 'month')->forItem($this->broadband)->create(['planned_minor' => 39900, 'base_minor' => 39900, 'split_rule' => SplitRule::Equal, 'partner_ratio' => '0.5000000000', 'partner_part_minor' => 19950]);
    $this->travelTo('2026-12-18 12:00:00');
    $before = [CostMonth::query()->findOrFail($month->id)->getAttributes(), $month->lines()->orderBy('id')->get()->map->getAttributes()->all()];

    // A rule change effective in the closed month's range, a new item and an ended one.
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 900000, 'valid_from' => '2026-09-01']);
    $parking = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Parkering']);
    CostItemVersion::factory()->for($parking, 'item')->create(['amount_minor' => 60000, 'valid_from' => '2026-08-01']);
    $this->broadband->update(['last_month' => '2026-09-01']);
    // And the refresher itself, asked directly.
    resolve(MonthRefresher::class)->refresh($month);

    $after = [CostMonth::query()->findOrFail($month->id)->getAttributes(), $month->lines()->orderBy('id')->get()->map->getAttributes()->all()];

    expect($after)->toBe($before)
        ->and($month->lines()->count())->toBe(2);
});

it('copes with an item that still exists but has no versions, inside a transaction', function (): void {
    $month = refresherMonth();
    $before = refresherLines($month)->map->getAttributes()->all();

    // Ended before December, so it has no line there, and its versions are about to go with it.
    $old = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Gammal', 'last_month' => '2026-10-01']);
    CostItemVersion::factory()->for($old, 'item')->create(['amount_minor' => 1000, 'valid_from' => '2026-08-01']);

    // Deleting the item announces the change while the item row is still there, without versions.
    DB::transaction(fn () => $old->delete());

    // The announcement alone, with the item present and versionless.
    $bare = CostItem::factory()->for($this->household)->for($this->housing, 'group')->create(['name' => 'Tom']);
    event(new CostRulesChanged($this->household, CarbonImmutable::parse('2026-08-01')));

    expect(refresherLines($month)->map->getAttributes()->all())->toBe($before)
        ->and($bare->exists)->toBeTrue();
});

it('plans every month on the rules as they stand once the months are locked', function (): void {
    $october = refresherMonth('2026-10');
    $november = refresherMonth('2026-11');
    $december = refresherMonth('2026-12');
    $injected = false;

    // Another request changes a rule and commits after this refresh was asked for and before it holds the months' locks.
    // Planning from rules read before the locks would write the other change over with the old amount.
    DB::listen(function ($query) use (&$injected): void {
        if (! $injected && str_contains($query->sql, 'from "cost_months"') && str_ends_with($query->sql, 'for update')) {
            $injected = true;
            DB::table('cost_item_versions')->insert(['cost_item_id' => $this->broadband->id, 'amount_minor' => 49900, 'currency' => 'SEK', 'split_rule' => 'equal', 'valid_from' => '2026-11-01', 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 800000, 'valid_from' => '2026-11-01']);

    expect($injected)->toBeTrue()
        ->and(refresherLines($october)['Bredband']->planned_minor)->toBe(39900)
        ->and(refresherLines($november)['Avgift']->planned_minor)->toBe(800000)
        ->and(refresherLines($november)['Bredband']->planned_minor)->toBe(49900)
        ->and(refresherLines($december)['Bredband']->planned_minor)->toBe(49900);
});

it('locks the months it refreshes in month order before it reads the rules', function (): void {
    refresherMonth('2026-10');
    refresherMonth('2026-11');
    refresherMonth('2026-12');
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 800000, 'valid_from' => '2026-10-01']);

    $after = collect($statements)->search(fn (string $sql): bool => str_starts_with($sql, 'insert into "cost_item_versions"'));
    $later = collect($statements)->slice((int) $after + 1);
    $firstLock = $later->search(fn (string $sql): bool => str_contains($sql, 'from "cost_months"') && str_ends_with($sql, 'for update'));
    $rulesRead = $later->search(fn (string $sql): bool => str_contains($sql, 'from "cost_item_versions"'));

    expect($firstLock)->toBeInt()
        ->and($rulesRead)->toBeInt()
        ->and($firstLock)->toBeLessThan($rulesRead);
});
