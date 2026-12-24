<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\CostMonthLineShare;
use App\Costs\CostMonthMember;
use App\Costs\Exceptions\MonthAlreadyExists;
use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Costs\Exceptions\MonthInFuture;
use App\Costs\LineSource;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\MonthStatus;
use App\Costs\SplitRule;
use App\Costs\StoredMonthView;
use App\Households\Household;
use App\Households\MemberContribution;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use App\Utilities\UtilityReading;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 10000]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3800000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2100000, 'SEK'), 'valid_from' => '2026-08-01']);

    $this->housing = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $this->other = CostGroup::factory()->for($this->household)->create(['name' => 'Övrigt']);
});

/**
 * An item of the household with one version from the first of the month.
 */
function openerItem(CostGroup $group, string $name, int $minor, SplitRule $rule, string $from = '2026-08-01', string $currency = 'SEK'): CostItem
{
    $item = CostItem::factory()->for($group->household)->for($group, 'group')->create(['name' => $name, 'currency' => $currency]);
    CostItemVersion::factory()->for($item, 'item')->create(['amount_minor' => $minor, 'split_rule' => $rule, 'valid_from' => $from]);

    return $item;
}

function openMonth(string $month = '2026-12'): CostMonth
{
    return resolve(MonthOpener::class)->open(Household::query()->firstOrFail(), CarbonImmutable::parse($month.'-01'));
}

it('opens a month with a line per active item', function (): void {
    $rent = openerItem($this->housing, 'Avgift', 784550, SplitRule::IncomeShare);
    $broadband = openerItem($this->other, 'Bredband', 39900, SplitRule::Equal);
    // An item that ended in November and one that starts next year make no line in December.
    openerItem($this->other, 'Gammal', 1000, SplitRule::Equal)->update(['last_month' => '2026-11-01']);
    openerItem($this->other, 'Ny', 2000, SplitRule::Equal, '2027-01-01');

    $month = openMonth();

    expect($month->exists)->toBeTrue()
        ->and($month->status)->toBe(MonthStatus::Open)
        ->and($month->month->toDateString())->toBe('2026-12-01')
        ->and($month->household_id)->toBe($this->household->id)
        ->and($month->opened_at?->toDateTimeString())->toBe('2026-12-17 10:00:00')
        ->and($month->closed_at)->toBeNull()
        ->and($month->shared_total_minor)->toBeNull()
        ->and($month->participants->sole()->override_minor)->toBeNull()
        ->and($month->lines)->toHaveCount(2);

    [$first, $second] = $month->lines->all();

    // Lines come in the name order of the costs, each on the first of the month, from the rules.
    expect($first->cost_item_id)->toBe($rent->id)
        ->and($first->source)->toBe(LineSource::Rule)
        ->and($first->split_rule)->toBe(SplitRule::IncomeShare)
        ->and($first->currency)->toBe('SEK')
        ->and($first->planned_minor)->toBe(784550)
        ->and($first->actual_minor)->toBeNull()
        ->and($first->base_minor)->toBe(784550)
        ->and($first->rate)->toBeNull()
        ->and($first->rate_overridden)->toBeFalse()
        ->and($first->from_savings_minor)->toBe(0)
        ->and($first->occurred_on->toDateString())->toBe('2026-12-01')
        ->and($first->shares()->count())->toBe(0)
        ->and($second->cost_item_id)->toBe($broadband->id)
        ->and($second->split_rule)->toBe(SplitRule::Equal)
        ->and($first->effective()->equals(Money::of(784550, 'SEK')))->toBeTrue();
});

it('snapshots names, payer and partner', function (): void {
    $rent = openerItem($this->housing, 'Avgift', 784550, SplitRule::IncomeShare);

    $month = openMonth();

    $rent->update(['name' => 'Månadsavgift']);
    $this->housing->update(['name' => 'Bostad']);
    $this->household->update(['payer_id' => $this->alex->id]);

    $stored = CostMonth::query()->findOrFail($month->id);
    $line = $stored->lines->sole();

    expect($stored->payer_id)->toBe($this->sam->id)
        ->and($stored->participants->sole()->user_id)->toBe($this->alex->id)
        ->and($line->item_name)->toBe('Avgift')
        ->and($line->group_name)->toBe('Boende');
});

it('gives a utility line the reading total as its actual', function (): void {
    $electricity = CostItem::factory()->for($this->household)->for($this->housing, 'group')->electricity()->create(['name' => 'El']);
    CostItemVersion::factory()->for($electricity, 'item')->create(['split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);
    $water = CostItem::factory()->for($this->household)->for($this->housing, 'group')->metered()->create(['name' => 'Vatten']);
    CostItemVersion::factory()->for($water, 'item')->create(['split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);
    UtilityReading::factory()->for($electricity, 'item')->totalling(81400)->create(['month' => '2026-12-01']);
    UtilityReading::factory()->for($water, 'item')->totalling(30000)->create(['month' => '2026-11-01']);

    $lines = openMonth()->lines->keyBy('item_name');

    // El has a reading for December: that is its actual. Vatten has only an earlier one: an estimate and no actual.
    expect($lines['El']->actual_minor)->toBe(81400)
        ->and($lines['El']->planned_minor)->toBe(81400)
        ->and($lines['El']->base_minor)->toBe(81400)
        ->and($lines['Vatten']->actual_minor)->toBeNull()
        ->and($lines['Vatten']->planned_minor)->toBe(30000);
});

it('opens a month at most once even when called twice', function (): void {
    openerItem($this->housing, 'Avgift', 784550, SplitRule::IncomeShare);

    openMonth();

    expect(fn (): CostMonth => openMonth())->toThrow(MonthAlreadyExists::class)
        ->and(CostMonth::query()->count())->toBe(1)
        ->and(CostMonthLine::query()->count())->toBe(1);

    // The database holds the guarantee, not only the check before it.
    expect(fn () => DB::table('cost_months')->insert([
        'household_id' => $this->household->id,
        'month' => '2026-12-01',
        'status' => 'open',
        'payer_id' => $this->sam->id,
        'opened_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('answers the loser of a race with MonthAlreadyExists and writes nothing', function (): void {
    openerItem($this->housing, 'Avgift', 784550, SplitRule::IncomeShare);

    // The other request wins the unique index just before this one inserts its month.
    CostMonth::creating(function (): void {
        DB::table('cost_months')->insert([
            'household_id' => $this->household->id,
            'month' => '2026-12-01',
            'status' => 'open',
            'payer_id' => $this->sam->id,
            'opened_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    expect(fn (): CostMonth => openMonth())->toThrow(MonthAlreadyExists::class);
});

it('refuses a future month', function (): void {
    openerItem($this->housing, 'Avgift', 784550, SplitRule::IncomeShare);

    expect(fn (): CostMonth => openMonth('2027-01'))->toThrow(MonthInFuture::class)
        ->and(CostMonth::query()->count())->toBe(0);

    // The current month and an earlier one are fine.
    expect(openMonth('2026-12')->month->toDateString())->toBe('2026-12-01')
        ->and(openMonth('2026-10')->month->toDateString())->toBe('2026-10-01');
});

it('leaves base null and the month usable when a rate is unavailable', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 500)]);
    openerItem($this->other, 'Netflix', 1299, SplitRule::Equal, currency: 'EUR');
    openerItem($this->housing, 'Avgift', 784550, SplitRule::IncomeShare);

    $month = openMonth();
    $lines = $month->lines->keyBy('item_name');

    expect($month->exists)->toBeTrue()
        ->and($lines)->toHaveCount(2)
        ->and($lines['Netflix']->currency)->toBe('EUR')
        ->and($lines['Netflix']->planned_minor)->toBe(1299)
        ->and($lines['Netflix']->base_minor)->toBeNull()
        ->and($lines['Netflix']->rate)->toBeNull()
        ->and($lines['Netflix']->rate_date)->toBeNull()
        ->and($lines['Avgift']->base_minor)->toBe(784550);
});

it('converts a foreign line at the rate of its date', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-01","rates":{"SEK":11.5}}')]);
    openerItem($this->other, 'Netflix', 1299, SplitRule::Equal, currency: 'EUR');

    $line = openMonth()->lines->sole();

    expect($line->planned_minor)->toBe(1299)
        ->and($line->base_minor)->toBe(14939)
        ->and($line->rate)->toBe('11.50000000')
        ->and($line->rate_date?->toDateString())->toBe('2026-12-01')
        ->and($line->rate_overridden)->toBeFalse();
});

it('fails with a reason when the household is not ready', function (): void {
    openerItem($this->housing, 'Avgift', 784550, SplitRule::IncomeShare);

    $this->household->update(['payer_id' => null]);
    expect(fn (): CostMonth => openMonth())->toThrow(MonthCannotBePlanned::class, 'payer');

    $this->household->update(['payer_id' => $this->sam->id]);
    $this->alex->incomes()->delete();
    expect(fn (): CostMonth => openMonth())->toThrow(MonthCannotBePlanned::class, 'Alex')
        ->and(CostMonth::query()->count())->toBe(0)
        ->and(Audit::query()->where('auditable_type', 'cost_month')->count())->toBe(0);
});

it('opens, shows and closes a month for a person living alone without an income', function (): void {
    $alone = Household::factory()->create();
    $robin = User::factory()->inHousehold($alone)->create(['name' => 'Robin']);
    $alone->update(['payer_id' => $robin->id]);
    $group = CostGroup::factory()->for($alone)->create();
    openerItem($group, 'Hyra', 900000, SplitRule::IncomeShare);
    openerItem($group, 'Bredband', 39900, SplitRule::Equal);

    $month = resolve(MonthOpener::class)->open($alone, CarbonImmutable::parse('2026-12-01'));
    $open = StoredMonthView::of($month->fresh());
    $closed = StoredMonthView::of(resolve(MonthCloser::class)->close($month, $robin));

    expect($month->payer_id)->toBe($robin->id)
        ->and($month->participants)->toHaveCount(0)
        ->and($month->fresh()->shared_total_minor)->toBe(939900)
        ->and(CostMonthLineShare::query()->count())->toBe(0);

    foreach ([$open, $closed] as $view) {
        expect($view->split->shared->minor)->toBe(939900)
            ->and($view->split->transfers)->toBe([])
            ->and($view->split->payerRemainder->minor)->toBe(939900)
            ->and($view->lines[0]->share->payerPart->minor + $view->lines[1]->share->payerPart->minor)->toBe(939900);
    }
});

it('opens and closes a month for four people, one on a fixed amount', function (): void {
    $kim = User::factory()->inHousehold($this->household)->create(['name' => 'Kim']);
    $robin = User::factory()->inHousehold($this->household)->notContributing()->create(['name' => 'Robin']);
    MemberContribution::factory()->create(['user_id' => $robin->id, 'kind' => ContributionKind::Fixed, 'amount_minor' => 180000, 'valid_from' => '2026-12-01']);
    // Robin has no income, and needs none: only those on a share do.
    MemberIncome::factory()->for($kim)->create(['amount' => Money::of(600000, 'SEK'), 'valid_from' => '2026-08-01']);
    openerItem($this->housing, 'Avgift', 784550, SplitRule::IncomeShare);
    openerItem($this->other, 'Bredband', 39900, SplitRule::Equal);

    $month = openMonth();

    expect($month->participants->map(fn (CostMonthMember $member): array => [$member->user_id, $member->kind, $member->fixed_minor, $member->calculated_minor])->all())->toBe([
        [$this->alex->id, ContributionKind::Share, null, null],
        [$kim->id, ContributionKind::Share, null, null],
        [$robin->id, ContributionKind::Fixed, 180000, null],
    ]);

    $open = StoredMonthView::of($month->fresh());
    $closed = resolve(MonthCloser::class)->close($month, $this->sam);
    $shares = CostMonthLineShare::query()->orderBy('cost_month_line_id')->orderBy('user_id')->get();

    // Of 38 000, 21 000 and 6 000 kronor, Alex has 32,31 % and Kim 9,23 %. Robin's 1 800 kronor lower Alex's parts of
    // 2 667,70 by 582,43 and Kim's of 857,20 by 187,15, and each is then rounded up to a hundred.
    expect($shares->map(fn (CostMonthLineShare $share): array => [$share->user_id, $share->ratio, $share->part_minor])->all())->toBe([
        [$this->alex->id, '0.3230769231', 253470],
        [$kim->id, '0.0923076923', 72420],
        [$this->alex->id, '0.3333333333', 13300],
        [$kim->id, '0.3333333333', 13300],
    ])
        ->and($closed->participants->pluck('calculated_minor')->all())->toBe([210000, 70000, 180000])
        ->and($closed->shared_total_minor)->toBe(824450)
        ->and($open->split->payerRemainder->minor)->toBe(364450);

    // Closed, the month stays as it was whatever changes afterwards.
    MemberIncome::factory()->for($kim)->create(['amount' => Money::of(9900000, 'SEK'), 'valid_from' => '2026-12-01']);
    $this->household->update(['transfer_rounding_minor' => 1]);

    expect(StoredMonthView::of($closed->fresh())->split)->toEqual($open->split)
        ->and(array_column(StoredMonthView::of($closed->fresh())->lines, 'share'))->toEqual(array_column($open->lines, 'share'));
});

it('uses a contribution that changed while the month was being opened', function (): void {
    openerItem($this->housing, 'Avgift', 784550, SplitRule::IncomeShare);
    $changed = false;

    // Another request changes the contribution after the first look and before this one holds the household's lock.
    DB::listen(function ($query) use (&$changed): void {
        if (! $changed && str_contains($query->sql, 'from "households"') && str_contains($query->sql, 'for key share')) {
            $changed = true;
            DB::table('member_contributions')->insert(['user_id' => $this->alex->id, 'kind' => 'fixed', 'amount_minor' => 150000, 'currency' => 'SEK', 'valid_from' => '2026-12-01']);
        }
    });

    $member = openMonth()->participants->sole();

    expect($changed)->toBeTrue()
        ->and($member->kind)->toBe(ContributionKind::Fixed)
        ->and($member->fixed_minor)->toBe(150000);
});

it('refuses a month when someone without an income joined while it was being opened', function (): void {
    openerItem($this->housing, 'Avgift', 784550, SplitRule::IncomeShare);
    $kim = User::factory()->inHousehold($this->household)->notContributing()->create(['name' => 'Kim']);
    $joined = false;

    DB::listen(function ($query) use ($kim, &$joined): void {
        if (! $joined && str_contains($query->sql, 'from "households"') && str_contains($query->sql, 'for key share')) {
            $joined = true;
            DB::table('member_contributions')->insert(['user_id' => $kim->id, 'kind' => 'share', 'currency' => 'SEK', 'valid_from' => '2026-12-01']);
        }
    });

    expect(fn (): CostMonth => openMonth())->toThrow(MonthCannotBePlanned::class, 'Kim')
        ->and(CostMonth::query()->count())->toBe(0);
});
