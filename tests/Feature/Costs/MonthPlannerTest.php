<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Costs\MonthPlanner;
use App\Costs\PlannedLine;
use App\Costs\PlannedMonth;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberContribution;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use App\Utilities\UtilityReading;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 10000]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);

    // Invented incomes of 36 400 kr and 24 800 kr: a 59,5 / 40,5 split.
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3640000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2480000, 'SEK'), 'valid_from' => '2026-08-01']);

    $this->housing = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $this->other = CostGroup::factory()->for($this->household)->create(['name' => 'Övrigt']);
});

/**
 * An item of the household with one version from the first of the month.
 */
function plannedItem(CostGroup $group, string $name, ?int $minor, SplitRule $rule, string $from = '2026-08-01', string $currency = 'SEK'): CostItem
{
    $item = CostItem::factory()->for($group->household)->for($group, 'group')->create(['name' => $name, 'currency' => $currency]);
    CostItemVersion::factory()->for($item, 'item')->create(['amount_minor' => $minor, 'split_rule' => $rule, 'valid_from' => $from]);

    return $item;
}

/**
 * A utility item (electricity or water) with a version from the first of the month; its amount comes from readings.
 */
function plannedUtility(CostGroup $group, string $name, bool $electricity, string $from = '2026-08-01'): CostItem
{
    $factory = CostItem::factory()->for($group->household)->for($group, 'group');
    $item = ($electricity ? $factory->electricity() : $factory->metered())->create(['name' => $name]);
    CostItemVersion::factory()->for($item, 'item')->create(['split_rule' => SplitRule::Equal, 'valid_from' => $from]);

    return $item;
}

/**
 * @param  Closure(): mixed  $work
 */
function queriesDuring(Closure $work): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('reproduces a sheet month', function (): void {
    plannedItem($this->housing, 'Månadsavgift', 784550, SplitRule::IncomeShare);
    plannedItem($this->housing, 'Bränsle', 123475, SplitRule::IncomeShare);
    plannedItem($this->housing, 'Inglasning', 31230, SplitRule::IncomeShare);
    plannedItem($this->housing, 'Lån', 1673400, SplitRule::IncomeShare);
    $electricity = plannedUtility($this->housing, 'El', electricity: true);
    $water = plannedUtility($this->housing, 'Vatten', electricity: false);
    plannedItem($this->other, 'Bredband', 39900, SplitRule::Equal);
    plannedItem($this->other, 'Hemförsäkring', 28550, SplitRule::Equal);
    plannedItem($this->other, 'Förskola', 184700, SplitRule::Equal);
    UtilityReading::factory()->for($electricity, 'item')->totalling(59700)->create(['month' => '2026-09-01']);
    UtilityReading::factory()->for($water, 'item')->totalling(137000)->create(['month' => '2026-09-01']);

    $month = MonthPlanner::for($this->household)->plan(CarbonImmutable::parse('2026-09-15'));
    $lines = collect($month->lines)->keyBy(fn (PlannedLine $line): string => $line->itemName);

    expect($month->month->toDateString())->toBe('2026-09-01')
        ->and($month->lines)->toHaveCount(9)
        ->and($month->payerId)->toBe($this->sam->id)
        ->and(array_column($month->split->transfers, 'userId'))->toBe([$this->alex->id])
        // Income-share lines at the partner's 40,52 %, the rest half each; every line explains itself.
        ->and($lines['Månadsavgift']->share->parts[$this->alex->id]->minor)->toBe(317922)
        ->and($lines['Månadsavgift']->share->payerPart->minor)->toBe(466628)
        ->and($lines['Månadsavgift']->share->ratios[$this->alex->id])->toBe('0.4052287582')
        ->and($lines['Bränsle']->share->parts[$this->alex->id]->minor)->toBe(50036)
        ->and($lines['Inglasning']->share->parts[$this->alex->id]->minor)->toBe(12655)
        ->and($lines['Lån']->share->parts[$this->alex->id]->minor)->toBe(678110)
        ->and($lines['Lån']->groupName)->toBe('Boende')
        ->and($lines['Lån']->basis)->toBe('rule')
        ->and($lines['El']->original->minor)->toBe(59700)
        ->and($lines['El']->basis)->toBe('rule')
        ->and($lines['El']->share->ratios[$this->alex->id])->toBe('0.5000000000')
        ->and($lines['Vatten']->share->parts[$this->alex->id]->minor)->toBe(68500)
        ->and($lines['Förskola']->share->parts[$this->alex->id]->minor)->toBe(92350)
        ->and($lines['Hemförsäkring']->share->parts[$this->alex->id]->minor)->toBe(14275)
        ->and($lines['Bredband']->groupName)->toBe('Övrigt')
        ->and($lines['Bredband']->estimatedRate)->toBeFalse()
        ->and($month->split->total->minor)->toBe(3062505)
        ->and($month->split->fromSavings->minor)->toBe(0)
        ->and($month->split->shared->minor)->toBe(3062505)
        ->and($month->split->transfers[0]->parts->minor)->toBe(1283648)
        ->and($month->split->transfers[0]->calculated->minor)->toBe(1290000)
        ->and($month->split->transfers[0]->effective->minor)->toBe(1290000)
        ->and($month->split->payerRemainder->minor)->toBe(1772505)
        ->and($month->split->transfers[0]->overrideReason)->toBeNull();
});

it('uses the version in force and the estimate for utilities', function (): void {
    $rent = plannedItem($this->housing, 'Avgift', 100000, SplitRule::IncomeShare, '2026-08-01');
    CostItemVersion::factory()->for($rent, 'item')->create(['amount_minor' => 120000, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-10-01']);
    $rent->update(['last_month' => '2026-11-01']);
    $electricity = plannedUtility($this->housing, 'El', electricity: true, from: '2026-05-01');

    foreach (['2026-06-01' => 40100, '2026-07-01' => 36900, '2026-08-01' => 59700] as $readingMonth => $total) {
        UtilityReading::factory()->for($electricity, 'item')->totalling($total)->create(['month' => $readingMonth]);
    }

    // The incomes reach back far enough to plan the months before the readings.
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3640000, 'SEK'), 'valid_from' => '2026-01-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2480000, 'SEK'), 'valid_from' => '2026-01-01']);

    $planner = MonthPlanner::for($this->household);
    $line = fn (string $month, string $name): ?PlannedLine => collect($planner->plan(CarbonImmutable::parse($month))->lines)
        ->first(fn (PlannedLine $line): bool => $line->itemName === $name);

    // The version in force, with the rule it carries.
    expect($line('2026-09-01', 'Avgift')?->original->minor)->toBe(100000)
        ->and($line('2026-09-01', 'Avgift')?->splitRule)->toBe(SplitRule::IncomeShare)
        ->and($line('2026-10-01', 'Avgift')?->original->minor)->toBe(120000)
        ->and($line('2026-10-01', 'Avgift')?->splitRule)->toBe(SplitRule::Equal)
        ->and($line('2026-11-01', 'Avgift')?->original->minor)->toBe(120000)
        // After its last month the item makes no line.
        ->and($line('2026-12-01', 'Avgift'))->toBeNull()
        // A reading is the month's own figure.
        ->and($line('2026-08-01', 'El')?->original->minor)->toBe(59700)
        ->and($line('2026-08-01', 'El')?->basis)->toBe('rule')
        // No reading for September: the average of the last three before it, (40 100 + 36 900 + 59 700) / 3.
        ->and($line('2026-09-01', 'El')?->original->minor)->toBe(45567)
        ->and($line('2026-09-01', 'El')?->basis)->toBe('estimate')
        ->and($line('2026-09-01', 'El')?->base?->minor)->toBe(45567)
        // Before any reading there is nothing to go on: zero, said plainly.
        ->and($line('2026-05-01', 'El')?->original->minor)->toBe(0)
        ->and($line('2026-05-01', 'El')?->base?->minor)->toBe(0)
        ->and($line('2026-05-01', 'El')?->basis)->toBe('no_data');
});

it('fails with a reason when there is no payer or no income', function (): void {
    $month = CarbonImmutable::parse('2026-09-01');
    $reasons = [];

    $this->household->update(['payer_id' => null]);
    $reasons[] = rescue(fn (): MonthPlanner => MonthPlanner::for($this->household->refresh()), fn (Throwable $e): Throwable => $e, false);
    $this->household->update(['payer_id' => $this->sam->id]);

    $this->alex->incomes()->delete();
    $reasons[] = rescue(fn (): PlannedMonth => MonthPlanner::for($this->household)->plan($month), fn (Throwable $e): Throwable => $e, false);

    // A month before anyone's income started is a month without income too.
    $this->alex->incomes()->create(['amount' => Money::of(2480000, 'SEK'), 'valid_from' => '2026-08-01']);
    $reasons[] = rescue(fn (): PlannedMonth => MonthPlanner::for($this->household)->plan(CarbonImmutable::parse('2026-07-01')), fn (Throwable $e): Throwable => $e, false);

    expect($reasons)->each->toBeInstanceOf(MonthCannotBePlanned::class);

    $messages = array_map(fn (Throwable $e): string => $e->getMessage(), $reasons);

    expect(array_unique($messages))->toHaveCount(3)
        ->and($messages[0])->toContain('payer')
        ->and($messages[1])->toContain('Alex')->toContain('2026-09')
        ->and($messages[2])->toContain('Sam')->toContain('2026-07');
});

it('plans 240 months without extra queries', function (): void {
    plannedItem($this->housing, 'Avgift', 100000, SplitRule::IncomeShare);
    $electricity = plannedUtility($this->housing, 'El', electricity: true);
    plannedUtility($this->housing, 'Vatten', electricity: false);
    UtilityReading::factory()->for($electricity, 'item')->create(['month' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2500000, 'SEK'), 'valid_from' => '2030-01-01']);
    $first = CarbonImmutable::parse('2026-09-01');

    $planner = null;
    $one = queriesDuring(function () use (&$planner, $first): void {
        $planner = MonthPlanner::for($this->household);
        $planner->plan($first);
    });
    $many = queriesDuring(function () use ($first): void {
        $planner = MonthPlanner::for($this->household);

        foreach (range(0, 239) as $offset) {
            $planner->plan($first->addMonthsNoOverflow($offset));
        }
    });
    $again = queriesDuring(fn (): PlannedMonth => $planner->plan($first));

    expect($one)->toBeGreaterThan(0)
        ->and($many)->toBe($one)
        ->and($again)->toBe(0);
});

it('converts a foreign item at todays rate and flags it', function (): void {
    $this->travelTo('2026-12-17 10:00:00');
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-17","rates":{"SEK":11.5}}')]);
    plannedItem($this->other, 'Netflix', 1299, SplitRule::Equal, currency: 'EUR');
    plannedItem($this->other, 'Disney+', 999, SplitRule::Equal, currency: 'EUR');
    plannedItem($this->other, 'Bredband', 39900, SplitRule::Equal);

    $planner = MonthPlanner::for($this->household);
    $december = $planner->plan(CarbonImmutable::parse('2026-12-01'));
    $january = $planner->plan(CarbonImmutable::parse('2027-01-01'));
    $netflix = collect($december->lines)->first(fn (PlannedLine $line): bool => $line->itemName === 'Netflix');
    $broadband = collect($december->lines)->first(fn (PlannedLine $line): bool => $line->itemName === 'Bredband');

    // 12,99 EUR at 11,50 is 149,385 kr, which rounds half up to 149,39 kr.
    expect($netflix?->original->equals(Money::of(1299, 'EUR')))->toBeTrue()
        ->and($netflix?->base?->equals(Money::of(14939, 'SEK')))->toBeTrue()
        ->and($netflix?->estimatedRate)->toBeTrue()
        ->and($netflix?->rate)->toBe('11.50000000')
        ->and($netflix?->rateDate?->toDateString())->toBe('2026-12-17')
        ->and($broadband?->estimatedRate)->toBeFalse()
        ->and($broadband?->rate)->toBeNull()
        // 9,99 EUR is 114,885 kr: 114,89 kr.
        ->and($december->split->total->minor)->toBe(14939 + 11489 + 39900)
        ->and($january->split->total->minor)->toBe($december->split->total->minor);

    // One rate per currency: neither the second item nor the second month asks the source again.
    Http::assertSentCount(1);
});

it('does not ask for a rate when nothing needs converting', function (): void {
    Http::fake();
    plannedItem($this->other, 'Bredband', 39900, SplitRule::Equal);

    MonthPlanner::for($this->household)->plan(CarbonImmutable::parse('2026-09-01'));

    Http::assertNothingSent();
});

it('plans a month for a person living alone without an income', function (): void {
    $alone = Household::factory()->create();
    $robin = User::factory()->inHousehold($alone)->create();
    $alone->update(['payer_id' => $robin->id]);
    plannedItem(CostGroup::factory()->for($alone)->create(), 'Hyra', 900000, SplitRule::IncomeShare);

    $month = MonthPlanner::for($alone)->plan(CarbonImmutable::parse('2026-09-01'));

    expect($month->payerId)->toBe($robin->id)
        ->and($month->split->transfers)->toBe([])
        ->and($month->split->payerRemainder->minor)->toBe(900000);
});

it('follows a contribution from the month it changes', function (): void {
    plannedItem($this->housing, 'Avgift', 784550, SplitRule::IncomeShare);
    MemberContribution::factory()->create(['user_id' => $this->alex->id, 'kind' => ContributionKind::Fixed, 'amount_minor' => 150050, 'valid_from' => '2026-10-01']);
    $planner = MonthPlanner::for($this->household);

    $september = $planner->plan(CarbonImmutable::parse('2026-09-01'))->split;
    $october = $planner->plan(CarbonImmutable::parse('2026-10-01'))->split;

    // A fixed amount is not rounded.
    expect([$september->transfers[0]->effective->minor, $september->payerRemainder->minor])->toBe([320000, 464550])
        ->and([$october->transfers[0]->effective->minor, $october->payerRemainder->minor])->toBe([150050, 634500]);
});
