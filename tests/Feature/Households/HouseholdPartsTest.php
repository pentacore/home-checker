<?php

declare(strict_types=1);

use App\Categories\Category;
use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\Forecast;
use App\Costs\LineEditor;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\HouseholdPart;
use App\Households\HouseholdPartLine;
use App\Households\HouseholdParts;
use App\Households\HouseholdPartState;
use App\Households\MemberIncome;
use App\Households\MemberRole;
use App\Households\OwnTransfers;
use App\Models\User;
use App\Money\Money;
use App\Utilities\UtilityReading;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\StatisticsFixtures;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    // Sam pays, Kim is on a share and earns as much, Robin pays 1 500 a month. The month costs 9 001:
    // Kim has half of it, 4 500,50, less half of Robin's 1 500, so 3 750,50, which is rounded up to 3 751.
    // Sam has what is left: 9 001 - 3 751 - 1 500 = 3 750.
    $this->household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 100]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam']);
    $this->kim = User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Kim']);
    $this->robin = User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Robin']);
    $this->robin->contributions()->sole()->update(['kind' => ContributionKind::Fixed, 'amount_minor' => 150000]);
    $this->household->update(['payer_id' => $this->sam->id]);

    foreach ([$this->sam, $this->kim] as $member) {
        MemberIncome::factory()->for($member)->create(['amount' => Money::of(3000000, 'SEK'), 'valid_from' => '2026-08-01']);
    }

    $this->group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $this->rent = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Avgift']);
    CostItemVersion::factory()->for($this->rent, 'item')->create(['amount_minor' => 900100, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);
});

/**
 * @return list<CarbonImmutable>
 */
function partMonths(string $first, int $count): array
{
    return array_map(fn (int $offset): CarbonImmutable => CarbonImmutable::parse($first.'-01')->addMonthsNoOverflow($offset), range(0, $count - 1));
}

function partIn(User $member, string $month): HouseholdPart
{
    return HouseholdParts::of($member, partMonths($month, 1))[$month];
}

function openPartMonth(string $month): CostMonth
{
    return resolve(MonthOpener::class)->open(test()->household->refresh(), CarbonImmutable::parse($month.'-01'));
}

/**
 * The part in short: its amount in öre, or its state when it has none.
 */
function partFigure(HouseholdPart $part): int|string
{
    expect($part->amount instanceof Money)->toBe($part->state === HouseholdPartState::Amount);

    return $part->amount instanceof Money ? $part->amount->minor : $part->state->value;
}

/**
 * How many queries the callback asks.
 */
function partQueries(Closure $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

it('gives the payer the shared total less the transfers', function (): void {
    expect(partFigure(partIn($this->sam, '2026-12')))->toBe(375000);

    $month = openPartMonth('2026-12');
    expect(partFigure(partIn($this->sam, '2026-12')))->toBe(375000);

    // Kim transfers 3 000 instead: 9 001 - 3 000 - 1 500.
    $month->participants()->where('user_id', $this->kim->id)->sole()->update(['override_minor' => 300000, 'override_reason' => 'Agreed']);
    expect(partFigure(partIn($this->sam, '2026-12')))->toBe(450100);
});

it('gives the payer a surplus as an amount below zero', function (): void {
    // Robin's 10 000 is more than the 9 001 the month costs, so Kim has nothing left to transfer.
    $this->robin->contributions()->sole()->update(['amount_minor' => 1000000]);

    expect(partFigure(partIn($this->sam, '2026-12')))->toBe(-99900)
        ->and(partFigure(partIn($this->kim, '2026-12')))->toBe(0);
});

it('gives a sharer and a fixed contributor their transfer in effect', function (?int $kimOverride, ?int $robinOverride, int $kim, int $robin): void {
    $month = openPartMonth('2026-12');

    foreach ([[$this->kim, $kimOverride], [$this->robin, $robinOverride]] as [$member, $override]) {
        if ($override !== null) {
            $month->participants()->where('user_id', $member->id)->sole()->update(['override_minor' => $override, 'override_reason' => 'Agreed']);
        }
    }

    expect(partFigure(partIn($this->kim, '2026-12')))->toBe($kim)
        ->and(partFigure(partIn($this->robin, '2026-12')))->toBe($robin)
        // The month after is planned, and an override belongs to its own month.
        ->and(partFigure(partIn($this->kim, '2027-01')))->toBe(375100)
        ->and(partFigure(partIn($this->robin, '2027-01')))->toBe(150000);
})->with([
    'without an override' => [null, null, 375100, 150000],
    'with an override' => [300000, 100000, 300000, 100000],
]);

it('gives someone living alone the whole month', function (): void {
    $home = Household::factory()->create();
    $alex = User::factory()->inHousehold($home)->create(['name' => 'Alex']);
    $home->update(['payer_id' => $alex->id]);
    $group = CostGroup::factory()->for($home)->create();
    $rent = CostItem::factory()->for($home)->for($group, 'group')->create();
    CostItemVersion::factory()->for($rent, 'item')->create(['amount_minor' => 612345, 'split_rule' => SplitRule::IncomeShare, 'valid_from' => '2026-08-01']);

    // Without an income: there is nobody to compare it with.
    expect(partFigure(partIn($alex, '2026-12')))->toBe(612345);
});

it('tells no part from a household without a payer', function (): void {
    openPartMonth('2026-11');
    $this->kim->contributions()->create(['kind' => ContributionKind::None, 'currency' => 'SEK', 'valid_from' => '2026-12-01']);

    expect(partIn($this->kim, '2026-12'))->toEqual(new HouseholdPart(HouseholdPartState::NoPart, null, incomplete: false, stored: false, closed: false));

    $this->household->update(['payer_id' => null]);

    foreach ([$this->sam, $this->kim, $this->robin] as $member) {
        expect(partIn($member->refresh(), '2026-12'))->toEqual(new HouseholdPart(HouseholdPartState::NotReady, null, incomplete: false, stored: false, closed: false));
    }

    // The stored month has its own payer, also when it is asked for after one that has none.
    $parts = HouseholdParts::of($this->sam, [CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-11-01')]);
    expect(array_map(partFigure(...), $parts))->toBe(['2026-12' => 'not_ready', '2026-11' => 375000]);
});

it('uses the payer and the people a stored month is stored with', function (): void {
    openPartMonth('2026-11');
    $alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    MemberIncome::factory()->for($alex)->create(['amount' => Money::of(3000000, 'SEK'), 'valid_from' => '2026-08-01']);
    $this->household->update(['payer_id' => $alex->id]);
    // Kim has moved out since; their income still counts in November.
    $this->kim->update(['household_id' => null]);

    // December: Sam and Alex share, so Sam transfers what Kim did and Alex pays the rest.
    expect(array_map(partFigure(...), HouseholdParts::of($this->sam->refresh(), partMonths('2026-11', 2))))->toBe(['2026-11' => 375000, '2026-12' => 375100])
        ->and(array_map(partFigure(...), HouseholdParts::of($alex, partMonths('2026-11', 2))))->toBe(['2026-11' => 'no_part', '2026-12' => 375000]);
});

it('leaves one unknown month out without hiding the others', function (bool $opened): void {
    if ($opened) {
        openPartMonth('2026-12');
    }

    // Kim's income is known from the third month on.
    $this->kim->incomes()->sole()->update(['valid_from' => '2027-02-01']);
    $months = partMonths('2026-12', 12);

    $sam = HouseholdParts::of($this->sam, $months);
    $kim = HouseholdParts::of($this->kim, $months);
    $robin = HouseholdParts::of($this->robin, $months);

    expect(array_keys($sam))->toBe(['2026-12', '2027-01', '2027-02', '2027-03', '2027-04', '2027-05', '2027-06', '2027-07', '2027-08', '2027-09', '2027-10', '2027-11'])
        ->and(array_map(partFigure(...), array_values($sam)))->toBe(['not_ready', 'not_ready', ...array_fill(0, 10, 375000)])
        ->and(array_map(partFigure(...), array_values($kim)))->toBe(['not_ready', 'not_ready', ...array_fill(0, 10, 375100)])
        // A fixed amount does not wait for anyone's income.
        ->and(array_map(partFigure(...), array_values($robin)))->toBe(array_fill(0, 12, 150000))
        ->and($sam['2026-12']->stored)->toBe($opened);

    // Whatever order they are asked for in.
    expect(array_map(partFigure(...), HouseholdParts::of($this->sam, [$months[2], $months[0], $months[3]])))
        ->toBe(['2027-02' => 375000, '2026-12' => 'not_ready', '2027-03' => 375000]);
})->with(['planned' => false, 'stored' => true]);

it('is not ready while a cost waits for its exchange rate', function (): void {
    $month = openPartMonth('2026-12');
    $month->lines()->sole()->update(['base_minor' => null]);

    expect(partFigure(partIn($this->sam, '2026-12')))->toBe('not_ready')
        ->and(partFigure(partIn($this->kim, '2026-12')))->toBe('not_ready')
        ->and(partFigure(partIn($this->robin, '2026-12')))->toBe(150000);

    // An amount set by hand is known all the same.
    $month->participants()->where('user_id', $this->kim->id)->sole()->update(['override_minor' => 300000, 'override_reason' => 'Agreed']);
    expect(partFigure(partIn($this->kim, '2026-12')))->toBe(300000);
});

it('asks once for a rate that cannot be had, and hides only the months that need it', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 404)]);
    $streaming = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Streaming', 'currency' => 'EUR', 'last_month' => '2027-02-01']);
    CostItemVersion::factory()->for($streaming, 'item')->create(['amount_minor' => 1299, 'valid_from' => '2026-08-01']);

    $parts = HouseholdParts::of($this->sam, partMonths('2026-12', 4));

    expect(array_map(partFigure(...), array_values($parts)))->toBe(['not_ready', 'not_ready', 'not_ready', 375000]);
    Http::assertSentCount(1);
});

it('is not ready when the costs of a month add up to more than can be counted', function (): void {
    foreach (['Slott', 'Ö'] as $name) {
        $item = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => $name, 'last_month' => '2026-12-01']);
        CostItemVersion::factory()->for($item, 'item')->create(['amount_minor' => 9_000_000_000_000_000_000, 'valid_from' => '2026-12-01']);
    }

    expect(array_map(partFigure(...), array_values(HouseholdParts::of($this->sam, partMonths('2026-11', 3)))))->toBe([375000, 'not_ready', 375000])
        ->and(partFigure(partIn($this->robin, '2026-12')))->toBe(150000)
        ->and(OwnTransfers::of($this->kim)[0]['amount'])->toBeNull();
});

it('is not ready when one cost is too large to convert, and only in its month', function (): void {
    DB::table('exchange_rates')->insert(['date' => '2026-12-17', 'base' => 'EUR', 'quote' => 'SEK', 'rate' => '11', 'source_date' => '2026-12-17']);
    $castle = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Slott', 'currency' => 'EUR', 'last_month' => '2026-12-01']);
    CostItemVersion::factory()->for($castle, 'item')->create(['amount_minor' => 9_000_000_000_000_000_000, 'valid_from' => '2026-12-01']);

    expect(array_map(partFigure(...), array_values(HouseholdParts::of($this->sam, partMonths('2026-12', 2)))))->toBe(['not_ready', 375000]);
});

it('marks a month with a utility without readings as incomplete', function (bool $opened): void {
    $power = CostItem::factory()->electricity()->for($this->household)->for($this->group, 'group')->create(['name' => 'El']);
    CostItemVersion::factory()->for($power, 'item')->create(['amount_minor' => null, 'valid_from' => '2026-08-01']);

    if ($opened) {
        openPartMonth('2026-12');
    }

    // The electricity counts as nothing, so the figures are those of the rent alone.
    expect(partIn($this->sam, '2026-12'))->toEqual(new HouseholdPart(HouseholdPartState::Amount, Money::of(375000, 'SEK'), incomplete: true, stored: $opened, closed: false))
        ->and(partIn($this->kim, '2026-12'))->toEqual(new HouseholdPart(HouseholdPartState::Amount, Money::of(375100, 'SEK'), incomplete: true, stored: $opened, closed: false))
        // What Robin pays does not depend on it.
        ->and(partIn($this->robin, '2026-12'))->toEqual(new HouseholdPart(HouseholdPartState::Amount, Money::of(150000, 'SEK'), incomplete: false, stored: $opened, closed: false));

    // With a reading of the month before there is an estimate for the one after.
    UtilityReading::factory()->for($power, 'item')->create(['month' => '2026-12-01']);
    expect(partIn($this->sam, '2027-01')->incomplete)->toBeFalse();
})->with(['planned' => false, 'stored' => true]);

it('tells what the part of a manager is made of, and changes nothing else', function (string $state): void {
    $alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    MemberIncome::factory()->for($alex)->create(['amount' => Money::of(1000000, 'SEK'), 'valid_from' => '2026-08-01']);
    $category = Category::factory()->for($this->household)->create();
    $this->rent->update(['category_id' => $category->id]);

    if ($state !== 'planned') {
        $month = openPartMonth('2026-12');
        $line = resolve(LineEditor::class)->add($month, ['name' => 'Målning', 'group_name' => 'Boende', 'split_rule' => SplitRule::Equal, 'currency' => 'SEK', 'amount_minor' => 30001, 'from_savings_minor' => 10000, 'occurred_on' => '2026-12-05']);
        expect($line->item_name)->toBe('Målning');
    }

    if ($state === 'closed') {
        resolve(MonthCloser::class)->close($month, $this->sam);
    }

    foreach ([$this->sam, $alex, $this->kim, $this->robin] as $member) {
        $without = HouseholdParts::of($member->refresh(), partMonths('2026-12', 1))['2026-12'];
        $with = HouseholdParts::of($member, partMonths('2026-12', 1), withLines: true)['2026-12'];
        expect($without->lines)->toBeNull()
            ->and(new HouseholdPart($with->state, $with->amount, $with->incomplete, $with->stored, $with->closed))->toEqual($without);

        // Kim shares and Robin pays a fixed amount, and neither sees the costs.
        if (! $member->isManager()) {
            expect($with->lines)->toBeNull();

            continue;
        }

        $lines = array_map(fn (HouseholdPartLine $line): array => [$line->name, $line->categoryId, $line->share->minor], $with->lines ?? []);
        // Sam and Kim earn 30 000 and Alex 10 000; what is paid from savings is nobody's share: 200,01 among three.
        expect($lines)->toBe([
            ['Avgift', $category->id, $member->is($alex) ? 128586 : 385757],
            ...($state === 'planned' ? [] : [['Målning', null, 6667]]),
        ]);
        // Robin's 1 500 is taken off in proportion to the shares. Planned: Alex has 1 285,86 less 214,29, so 1 071,57, rounded up
        // to 1 072; Kim 3 215; Sam what is left of 9 001: 3 214. With the painting Alex pays 1 133, Kim 3 285 and Sam 3 283,01.
        expect($with->amount?->minor - array_sum(array_column($lines, 2)))->toBe(match (true) {
            $state === 'planned' => $member->is($alex) ? -21386 : -64357,
            default => $member->is($alex) ? -21953 : -64123,
        });
    }
})->with(['planned', 'open', 'closed']);

it('gives no lines to a fixed amount, nor when the shares are not known', function (): void {
    $this->kim->forceFill(['role' => MemberRole::Manager])->save();
    $month = openPartMonth('2026-12');
    $part = fn (): HouseholdPart => HouseholdParts::of($this->kim->refresh(), partMonths('2026-12', 1), withLines: true)['2026-12'];
    expect($part()->lines)->toHaveCount(1);

    $month->participants()->where('user_id', $this->kim->id)->sole()->update(['override_minor' => 300000, 'override_reason' => 'Agreed']);
    expect($part()->lines)->toHaveCount(1)->and($part()->amount?->minor)->toBe(300000);

    $month->lines()->sole()->update(['base_minor' => null]);
    expect($part()->lines)->toBeNull()->and($part()->sharesUnknown)->toBeTrue()->and($part()->amount?->minor)->toBe(300000);

    $month->lines()->sole()->update(['base_minor' => 900100]);
    $month->participants()->where('user_id', $this->kim->id)->sole()->update(['kind' => ContributionKind::Fixed, 'fixed_minor' => 100]);
    expect($part()->lines)->toBeNull()->and($part()->sharesUnknown)->toBeFalse();
});

it('agrees with OwnTransfers and the forecast', function (): void {
    // Closed long ago, closed with the rules above, open with an override, and planned from December on.
    StatisticsFixtures::months($this->household, '2026-06', '2026-09', '2026-07');
    resolve(MonthCloser::class)->close(openPartMonth('2026-10'), $this->sam);
    openPartMonth('2026-11')->participants()->where('user_id', $this->kim->id)->sole()->update(['override_minor' => 300000, 'override_reason' => 'Agreed']);

    $months = partMonths('2026-06', 18);
    $forecast = Forecast::months($this->household->refresh(), $months[0], 18);
    $listed = 0;

    foreach ([$this->sam, $this->kim, $this->robin] as $member) {
        $parts = HouseholdParts::of($member, $months);
        $own = collect(OwnTransfers::of($member))->keyBy(fn (array $transfer): string => $transfer['month']->format('Y-m'));
        $listed += $own->count();

        foreach ($forecast as $view) {
            $key = $view->month->format('Y-m');
            $transfer = array_find($view->split->transfers, fn ($transfer): bool => $transfer->userId === $member->id);
            $expected = $view->payerId === $member->id ? $view->split->payerRemainder : $transfer?->effective;

            expect($parts[$key])->toEqual(new HouseholdPart(
                $expected === null ? HouseholdPartState::NoPart : HouseholdPartState::Amount,
                $expected,
                incomplete: false,
                stored: $key < '2026-12',
                closed: $key < '2026-11',
            ));

            if ($own->has($key)) {
                expect($own[$key]['amount'])->toEqual($parts[$key]->amount);
            }
        }
    }

    // Kim is in the six stored months and the current one, Robin in the two that were opened and the current one.
    expect($listed)->toBe(7 + 3)
        ->and(partFigure(partIn($this->sam, '2026-10')))->toBe(375000)
        ->and(partFigure(partIn($this->robin, '2026-06')))->toBe('no_part');
});

it('asks no more queries for 13 months than for 2', function (): void {
    CostItemVersion::query()->update(['valid_from' => '2026-01-01']);
    MemberIncome::query()->update(['valid_from' => '2026-01-01']);

    foreach (partMonths('2026-05', 8) as $month) {
        openPartMonth($month->format('Y-m'));
    }

    foreach ([$this->sam, $this->kim, $this->robin] as $member) {
        // One stored and one planned month, against seven stored and six planned ones.
        $two = partQueries(fn (): array => HouseholdParts::of(User::query()->findOrFail($member->id), partMonths('2026-12', 2)));
        $many = partQueries(fn (): array => HouseholdParts::of(User::query()->findOrFail($member->id), partMonths('2026-06', 13)));

        expect($two)->toBeGreaterThan(0)->and($many)->toBe($two);

        $two = partQueries(fn (): array => HouseholdParts::of(User::query()->findOrFail($member->id), partMonths('2026-12', 2), withLines: true));
        $many = partQueries(fn (): array => HouseholdParts::of(User::query()->findOrFail($member->id), partMonths('2026-06', 13), withLines: true));
        expect($many)->toBe($two);
    }
});

it('writes nothing and locks nothing', function (): void {
    openPartMonth('2026-12');
    DB::flushQueryLog();
    DB::enableQueryLog();
    HouseholdParts::of($this->sam, partMonths('2026-12', 3));
    DB::disableQueryLog();

    foreach (array_column(DB::getQueryLog(), 'query') as $sql) {
        expect($sql)->toStartWith('select')->not->toContain('for update')
            ->not->toContain('for share')
            ->not->toContain('for no key update');
    }
});

it('answers for the month a date is in, and for no months with nothing', function (): void {
    openPartMonth('2026-12');

    expect(HouseholdParts::of($this->sam, []))->toBe([])
        ->and(array_map(partFigure(...), HouseholdParts::of($this->sam, [CarbonImmutable::parse('2026-12-31 23:00:00')])))->toBe(['2026-12' => 375000])
        ->and(HouseholdParts::of($this->sam, [CarbonImmutable::parse('2026-12-31 23:00:00')])['2026-12']->stored)->toBeTrue();
});
