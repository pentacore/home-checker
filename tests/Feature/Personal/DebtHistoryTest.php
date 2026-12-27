<?php

declare(strict_types=1);

use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\CollectedDraft;
use App\Personal\Debts\DebtDraft;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtForecasts;
use App\Personal\Debts\DebtHistory;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\DebtPlan;
use App\Personal\Debts\DebtRate;
use App\Personal\Debts\HistoryMonth;
use App\Personal\Debts\LoanDraft;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\OlderBalances;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PaymentInterval;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\PersonalHome;

/*
 * Billånet is 12 000 at 12 %, 1 % a month, paid with 1 000 a month from October 2026. Kreditkort has a bill of 5 000 in October
 * at 24 %, 2 % a month, with a fee of 30, paid with 1 000 a month, and 500 a month is bought with it. It is December.
 */
beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->sam = PersonalHome::make()->sam;
    $this->months = resolve(PersonalMonthEditor::class);
    $this->debts = resolve(DebtEditor::class);
    $this->loans = resolve(LoanEditor::class);
});

const TOLD = ['before', 'started', 'moved', 'new', 'correction', 'costs', 'paid', 'overpaid', 'after'];

function historyDebt(int $balance = 1200000, string $from = '2026-10', ?DebtPlan $plan = null, bool $isNew = false, DebtKind $kind = DebtKind::Loan, string $percent = '12', int $fee = 0, string $name = 'Billånet'): PersonalDebt
{
    $month = PersonalHome::month($from);

    return test()->debts->create(test()->sam, new DebtDraft($name, $kind, Money::of($balance, 'SEK'), $month, new DebtRate($month, $percent, $fee), $plan ?? PersonalHome::plan($from), null, false, isNew: $isNew));
}

function historyCard(int $balance = 500000, PaymentWay $way = PaymentWay::Same, int $purchases = 50000, bool $isNew = false): PersonalDebt
{
    return historyDebt($balance, plan: PersonalHome::plan('2026-10', way: $way, purchases: $purchases), isNew: $isNew, kind: DebtKind::Card, percent: '24', fee: 3000, name: 'Kreditkort');
}

/** Opens the months one after the other, each when it comes, and goes back to the day it was. */
function openHistoryMonths(string ...$months): void
{
    $now = CarbonImmutable::now();

    foreach ($months as $month) {
        test()->travelTo($month.'-17 10:00:00');
        test()->months->open(test()->sam, PersonalHome::month($month));
    }

    test()->travelTo($now);
}

function historyMonthOf(string $month): PersonalMonth
{
    return PersonalMonth::query()->where('user_id', test()->sam->id)->where('month', $month.'-01')->sole();
}

function payHistory(PersonalDebt $debt, string $month, ?int $minor): void
{
    test()->months->payDebt(historyMonthOf($month), $debt, ['amount' => $minor === null ? null : Money::of($minor, 'SEK')]);
}

function balanceOf(PersonalDebt $debt, string $month, int $minor, int $borrowed = 0): void
{
    test()->debts->setBalance($debt, PersonalHome::month($month), Money::of($minor, 'SEK'), Money::of($borrowed, 'SEK'));
}

function historyOf(PersonalDebt|DebtLoan $entered): DebtHistory
{
    $forecasts = DebtForecasts::for(test()->sam);

    return $entered instanceof DebtLoan ? DebtHistory::ofLoan($forecasts, $entered) : DebtHistory::of($forecasts, $entered);
}

function historyLoanNamed(PersonalDebt $debt, string $name): DebtLoan
{
    return $debt->loans()->where('name', $name)->sole();
}

/**
 * The figures that are not 0, by month; every month is held to the formula on the way.
 *
 * @return array<string, array<string, int>>
 */
function toldIn(DebtHistory $history): array
{
    $told = [];
    $before = 0;

    foreach ($history->months() as $month) {
        expect($month->beforeMinor)->toBe($before)
            ->and($month->afterMinor)->toBe($month->beforeMinor + $month->startedMinor + $month->movedMinor + $month->newMinor + $month->correctionMinor + $month->costsMinor - $month->paidMinor);
        $before = $month->afterMinor;
        $told[$month->month->format('Y-m')] = array_filter(array_combine(TOLD, array_map(fn (string $figure): int => $month->{$figure.'Minor'}, TOLD)));
    }

    return $told;
}

/**
 * One value of every month.
 *
 * @return array<string, mixed>
 */
function eachMonth(DebtHistory $history, Closure $value): array
{
    return array_column(array_map(fn (HistoryMonth $month): array => [$month->month->format('Y-m'), $value($month)], $history->months()), 1, 0);
}

it('explains each month of a debt', function (): void {
    $debt = historyDebt();
    openHistoryMonths('2026-10', '2026-11', '2026-12');
    payHistory($debt, '2026-11', 150000);
    balanceOf($debt, '2026-12', 1200000, borrowed: 200000);
    $history = historyOf($debt);

    expect(toldIn($history))->toBe([
        '2026-10' => ['started' => 1200000, 'costs' => 12000, 'paid' => 100000, 'after' => 1112000],
        '2026-11' => ['before' => 1112000, 'costs' => 11120, 'paid' => 150000, 'after' => 973120],
        '2026-12' => ['before' => 973120, 'new' => 200000, 'correction' => 26880, 'costs' => 12000, 'paid' => 100000, 'after' => 1112000],
    ])
        ->and(eachMonth($history, fn (HistoryMonth $month): int => $month->changeMinor()))->toBe(['2026-10' => -88000, '2026-11' => -138880, '2026-12' => 138880])
        ->and(eachMonth($history, fn (HistoryMonth $month): bool => $month->byPlan))->toBe(['2026-10' => true, '2026-11' => false, '2026-12' => true])
        ->and(eachMonth($history, fn (HistoryMonth $month): int => $month->plannedMinor))->toBe(['2026-10' => 100000, '2026-11' => 100000, '2026-12' => 100000])
        ->and(eachMonth($history, fn (HistoryMonth $month): bool => $month->isExpected))->toBe(['2026-10' => false, '2026-11' => false, '2026-12' => false])
        ->and($history->abovePlan())->toBe(50000)
        ->and($history->belowPlan())->toBe([]);
});

it('takes a balance at or below the forecast as a correction, whatever was borrowed', function (int $balance, array $told): void {
    $debt = historyDebt();
    balanceOf($debt, '2026-11', $balance, borrowed: 100000);

    expect(array_diff_key(toldIn(historyOf($debt))['2026-11'], ['before' => 0, 'costs' => 0, 'paid' => 0, 'after' => 0]))->toBe($told);
})->with([
    'below' => [1000000, ['correction' => -112000]],
    'as calculated' => [1112000, []],
    'above by less than was borrowed' => [1150000, ['new' => 38000]],
    'above by what was borrowed' => [1212000, ['new' => 100000]],
    'above by more' => [1212001, ['new' => 100000, 'correction' => 1]],
]);

it('keeps new borrowing at what was entered when an earlier payment is changed', function (int $paid, array $told): void {
    $debt = historyDebt();
    openHistoryMonths('2026-10', '2026-11', '2026-12');
    payHistory($debt, '2026-11', 150000);
    balanceOf($debt, '2026-12', 1200000, borrowed: 226880);
    payHistory($debt, '2026-11', $paid);

    expect(array_intersect_key(toldIn(historyOf($debt))['2026-12'], ['new' => 0, 'correction' => 0]))->toBe($told);
})->with([
    'more paid' => [200000, ['new' => 226880, 'correction' => 50000]],
    'as before' => [150000, ['new' => 226880]],
    'less paid' => [50000, ['new' => 126880]],
]);

it('takes all of the first balance as new on a new debt, also when it is corrected', function (): void {
    $debt = historyDebt(isNew: true);
    $first = fn (): array => toldIn(historyOf($debt))['2026-10'];

    expect($first())->toBe(['new' => 1200000, 'costs' => 12000, 'paid' => 100000, 'after' => 1112000])
        ->and(historyOf($debt)->months()[0]->changeMinor())->toBe(1112000);

    balanceOf($debt, '2026-10', 1300000);

    expect($first())->toBe(['new' => 1300000, 'costs' => 13000, 'paid' => 100000, 'after' => 1213000]);

    $this->debts->change($debt, ['is_new' => false]);

    expect($first())->toBe(['started' => 1300000, 'costs' => 13000, 'paid' => 100000, 'after' => 1213000]);
});

it('tells the interest of a quarterly debt in the month it is due', function (): void {
    $debt = historyDebt(plan: PersonalHome::plan('2026-10', 300000, PaymentInterval::Quarter, '2026-12'));

    expect(toldIn(historyOf($debt)))->toBe([
        '2026-10' => ['started' => 1200000, 'after' => 1200000],
        '2026-11' => ['before' => 1200000, 'after' => 1200000],
        '2026-12' => ['before' => 1200000, 'costs' => 36000, 'paid' => 300000, 'after' => 936000],
    ]);
});

it('corrects a quarterly debt between its payments, with the interest of the new balance', function (): void {
    $debt = historyDebt(plan: PersonalHome::plan('2026-10', 300000, PaymentInterval::Quarter, '2026-12'));
    balanceOf($debt, '2026-11', 1000000);

    expect(toldIn(historyOf($debt)))->toBe([
        '2026-10' => ['started' => 1200000, 'after' => 1200000],
        '2026-11' => ['before' => 1200000, 'correction' => -200000, 'after' => 1000000],
        '2026-12' => ['before' => 1000000, 'costs' => 30000, 'paid' => 300000, 'after' => 730000],
    ]);
});

it('takes an extra payment as above the plan', function (): void {
    $debt = historyDebt(plan: PersonalHome::plan('2026-10', 300000, PaymentInterval::Quarter, '2026-12'));
    openHistoryMonths('2026-10', '2026-11', '2026-12');
    payHistory($debt, '2026-11', 40000);
    $history = historyOf($debt);

    expect(eachMonth($history, fn (HistoryMonth $month): int => $month->plannedMinor))->toBe(['2026-10' => 0, '2026-11' => 0, '2026-12' => 300000])
        ->and($history->abovePlan())->toBe(40000);
});

it('lists the months in which only interest is left to pay', function (): void {
    $debt = historyDebt(plan: PersonalHome::plan('2026-10', 300000, PaymentInterval::Quarter, '2026-12'));
    openHistoryMonths('2026-10', '2026-11', '2026-12');
    payHistory($debt, '2026-10', 1200000);

    expect(toldIn(historyOf($debt)))->toBe([
        '2026-10' => ['started' => 1200000, 'paid' => 1200000],
        '2026-11' => [],
        '2026-12' => ['costs' => 12000, 'paid' => 12000],
    ]);

    // It waits still, though it is not due yet.
    $this->travelTo('2026-11-17 10:00:00');
    expect(array_keys(toldIn(historyOf($debt))))->toBe(['2026-10', '2026-11']);
});

it('names what was paid too much, and lists nothing after a debt is paid off', function (): void {
    $debt = historyDebt(100000);
    openHistoryMonths('2026-10', '2026-11', '2026-12');
    payHistory($debt, '2026-10', 150000);

    expect(toldIn(historyOf($debt)))->toBe(['2026-10' => ['started' => 100000, 'costs' => 1000, 'paid' => 101000, 'overpaid' => 49000]])
        ->and(historyOf($debt)->abovePlan())->toBe(1000)
        ->and(historyOf($debt)->belowPlan())->toBe([]);
});

it('lists a payment made after the debt was paid off', function (): void {
    $debt = historyDebt(200000);
    openHistoryMonths('2026-10', '2026-11', '2026-12');
    payHistory($debt, '2026-12', 1000);
    payHistory($debt, '2026-11', 50000);
    payHistory($debt, '2026-10', 202000);
    $history = historyOf($debt);

    expect(toldIn($history))->toBe([
        '2026-10' => ['started' => 200000, 'costs' => 2000, 'paid' => 202000],
        '2026-11' => ['overpaid' => 50000],
        '2026-12' => ['overpaid' => 1000],
    ])
        ->and($history->abovePlan())->toBe(102000)
        ->and($history->belowPlan())->toBe([])
        ->and(array_unique($history->coming()))->toBe(['2027-01' => 0]);
});

it('goes on when a debt that was paid off gets a new balance', function (): void {
    $debt = historyDebt(100000, from: '2026-08', plan: PersonalHome::plan('2026-08', 200000));
    balanceOf($debt, '2026-11', 300000, borrowed: 250000);

    expect(toldIn(historyOf($debt)))->toBe([
        '2026-08' => ['started' => 100000, 'costs' => 1000, 'paid' => 101000],
        '2026-11' => ['new' => 250000, 'correction' => 50000, 'costs' => 3000, 'paid' => 200000, 'after' => 103000],
        '2026-12' => ['before' => 103000, 'costs' => 1030, 'paid' => 104030],
    ]);
});

it('ends a month of a card with its next bill', function (?int $bill, array $told, bool $isExpected, int $change): void {
    $card = historyCard();

    if ($bill !== null) {
        balanceOf($card, '2026-11', $bill);
    }

    $history = historyOf($card);

    expect(toldIn($history)['2026-10'])->toBe(['started' => 500000, ...$told])
        ->and($history->months()[0]->isExpected)->toBe($isExpected)
        ->and($history->months()[0]->changeMinor())->toBe($change)
        // The bill of the present month is not there yet.
        ->and(array_last($history->months())->isExpected)->toBeTrue();
})->with([
    'no bill yet' => [null, ['new' => 50000, 'costs' => 11000, 'paid' => 100000, 'after' => 461000], true, -39000],
    'a bill above' => [520000, ['new' => 109000, 'costs' => 11000, 'paid' => 100000, 'after' => 520000], false, 20000],
    'a bill below' => [400000, ['correction' => -11000, 'costs' => 11000, 'paid' => 100000, 'after' => 400000], false, -100000],
    'a bill of what was left' => [411000, ['costs' => 11000, 'paid' => 100000, 'after' => 411000], false, -89000],
]);

it('takes the first bill of a new card as new with what is bought in its month', function (): void {
    expect(toldIn(historyOf(historyCard(isNew: true)))['2026-10'])->toBe(['new' => 550000, 'costs' => 11000, 'paid' => 100000, 'after' => 461000]);
});

it('ends the last month of an ended card with what is left', function (): void {
    $card = historyCard(way: PaymentWay::Full);
    $this->debts->end($card, PersonalHome::month('2026-12'));
    $history = historyOf($card);

    expect(toldIn($history))->toBe([
        '2026-10' => ['started' => 500000, 'new' => 50000, 'paid' => 500000, 'after' => 50000],
        '2026-11' => ['before' => 50000, 'paid' => 50000],
    ])
        ->and(eachMonth($history, fn (HistoryMonth $month): bool => $month->isExpected))->toBe(['2026-10' => true, '2026-11' => false])
        ->and(array_sum($history->coming()))->toBe(0);
});

it('adds no costs to an ended card that still owes', function (): void {
    $card = historyCard();
    // The editor refuses it, so what is stored is changed here.
    $card->update(['ended_from' => '2026-11-01']);

    $history = historyOf($card);

    // What is left stays, month after month, and nothing is planned or guessed.
    expect(toldIn($history))->toBe([
        '2026-10' => ['started' => 500000, 'paid' => 100000, 'after' => 400000],
        '2026-11' => ['before' => 400000, 'after' => 400000],
        '2026-12' => ['before' => 400000, 'after' => 400000],
    ])
        ->and(eachMonth($history, fn (HistoryMonth $month): array => [$month->plannedMinor, $month->byPlan, $month->isExpected]))->toBe([
            '2026-10' => [100000, true, false],
            '2026-11' => [0, false, false],
            '2026-12' => [0, false, false],
        ])
        ->and($history->belowPlan())->toBe([])
        ->and($history->coming())->toHaveCount(12)
        ->and(array_unique($history->coming()))->toBe(['2027-01' => 400000]);
});

it('moves a debt into the loans that took its place', function (): void {
    $debt = historyDebt(from: '2026-12');
    $this->travelTo('2027-02-17 10:00:00');
    $collected = $this->loans->create($this->sam, new CollectedDraft('Samlingslånet', 'SEK', PersonalHome::month('2027-01'), [
        PersonalHome::loan('Lån A', 700000, '12', 10000, cameWithMove: true),
        PersonalHome::loan('Lån B', 420000, '12', 10000, cameWithMove: true),
    ], PersonalHome::plan('2027-01'), null, false), null, [$debt]);

    expect(toldIn(historyOf($debt)))->toBe([
        '2026-12' => ['started' => 1200000, 'costs' => 12000, 'paid' => 100000, 'after' => 1112000],
        '2027-01' => ['before' => 1112000, 'moved' => -1112000],
    ])
        ->and(array_last(historyOf($debt)->months())->changeMinor())->toBe(0)
        ->and(array_last(historyOf($debt)->months())->byPlan)->toBeFalse()
        ->and(array_sum(historyOf($debt)->coming()))->toBe(0)
        ->and(toldIn(historyOf($collected))['2027-01'])->toBe(['moved' => 1112000, 'correction' => 8000, 'costs' => 11200, 'paid' => 100000, 'after' => 1031200])
        ->and(historyOf($collected)->months()[0]->changeMinor())->toBe(-80800)
        // By itself a loan has all of its first balance as moved.
        ->and(toldIn(historyOf(historyLoanNamed($collected, 'Lån A')))['2027-01'])->toBe(['moved' => 700000, 'costs' => 7000, 'paid' => 90000, 'after' => 617000])
        ->and(toldIn(historyOf(historyLoanNamed($collected, 'Lån B')))['2027-01'])->toBe(['moved' => 420000, 'costs' => 4200, 'paid' => 10000, 'after' => 414200]);
});

/**
 * A card with a bill of 500 in October that ends with that month, of which nothing was paid when `$paid` is 0, moved into a loan
 * of the same amount without interest, paid with 10 a month.
 *
 * @return array{PersonalDebt, PersonalDebt} the card and the collected debt
 */
function endedCardMoved(string $moved, int $paid = 0): array
{
    $card = test()->debts->create(test()->sam, new DebtDraft('Kreditkort', DebtKind::Card, Money::of(50000, 'SEK'), PersonalHome::month('2026-10'), new DebtRate(PersonalHome::month('2026-10'), '18', 0), PersonalHome::plan('2026-10', way: PaymentWay::Full), null, false));
    openHistoryMonths('2026-10');
    test()->debts->end($card, PersonalHome::month('2026-11'));
    payHistory($card, '2026-10', $paid);

    return [$card, PersonalHome::collected(test()->sam, [PersonalHome::loan(balance: 50000, percent: '0', minimum: 1000, cameWithMove: true)], PersonalHome::plan($moved, 1000), $moved, moves: [$card])];
}

it('moves a card that ended before and still owes, once', function (string $now): void {
    [$card, $collected] = endedCardMoved('2026-12');
    $this->travelTo($now);
    $into = ['2026-12' => ['moved' => 50000, 'paid' => 1000, 'after' => 49000]];

    expect(toldIn(historyOf($card)))->toBe([
        '2026-10' => ['started' => 50000, 'after' => 50000],
        '2026-11' => ['before' => 50000, 'after' => 50000],
        '2026-12' => ['before' => 50000, 'moved' => -50000],
    ])
        ->and(array_unique(array_values(historyOf($card)->coming())))->toBe([0])
        ->and(array_slice(toldIn(historyOf($collected)), 0, 1))->toBe($into)
        ->and(array_slice(toldIn(historyOf(historyLoanNamed($collected, 'Lån A'))), 0, 1))->toBe($into);
})->with(['the month it moves' => '2026-12-17 10:00:00', 'two months later' => '2027-02-17 10:00:00']);

it('has an ended card that still owes until the month to come in which it moves', function (): void {
    [$card, $collected] = endedCardMoved('2027-02');

    expect(toldIn(historyOf($card)))->toBe([
        '2026-10' => ['started' => 50000, 'after' => 50000],
        '2026-11' => ['before' => 50000, 'after' => 50000],
        '2026-12' => ['before' => 50000, 'after' => 50000],
    ])
        ->and(array_slice(historyOf($card)->coming(), 0, 3))->toBe(['2027-01' => 50000, '2027-02' => 0, '2027-03' => 0])
        ->and(historyOf($collected)->months())->toBe([])
        ->and(array_slice(historyOf($collected)->coming(), 0, 2))->toBe(['2027-02' => 49000, '2027-03' => 48000]);
});

it('moves a card in the month it ends', function (): void {
    [$card, $collected] = endedCardMoved('2026-11');

    expect(toldIn(historyOf($card)))->toBe([
        '2026-10' => ['started' => 50000, 'after' => 50000],
        '2026-11' => ['before' => 50000, 'moved' => -50000],
    ])
        ->and(toldIn(historyOf($collected))['2026-11'])->toBe(['moved' => 50000, 'paid' => 1000, 'after' => 49000]);
});

it('says nothing of the move of an ended card that owes nothing', function (): void {
    [$card, $collected] = endedCardMoved('2026-12', 50000);

    expect(toldIn(historyOf($card)))->toBe(['2026-10' => ['started' => 50000, 'paid' => 50000]])
        ->and(array_sum(historyOf($card)->coming()))->toBe(0)
        ->and(toldIn(historyOf($collected))['2026-12'])->toBe(['correction' => 50000, 'paid' => 1000, 'after' => 49000]);
});

it('ends the last month of a moved card with its next bill, and moves several debts at once', function (): void {
    $card = historyCard();
    $loan = historyDebt(from: '2026-11');
    $this->loans->create($this->sam, new CollectedDraft('Samlingslånet', 'SEK', PersonalHome::month('2026-12'), [
        PersonalHome::loan(balance: 1500000, cameWithMove: true),
        new LoanDraft('Lån B', Money::of(300000, 'SEK'), '9', 40000, isNew: true),
    ], PersonalHome::plan('2026-12', 180000), null, false), null, [$card, $loan]);
    $collected = $this->sam->personalDebts()->where('kind', DebtKind::Collected)->sole();

    // 4 610 - 1 000 = 3 610, with 72,20 in interest, 30 in fee and 500 bought.
    expect(toldIn(historyOf($card)))->toBe([
        '2026-10' => ['started' => 500000, 'new' => 50000, 'costs' => 11000, 'paid' => 100000, 'after' => 461000],
        '2026-11' => ['before' => 461000, 'new' => 50000, 'costs' => 10220, 'paid' => 100000, 'after' => 421220],
        '2026-12' => ['before' => 421220, 'moved' => -421220],
    ])
        ->and(array_intersect_key(toldIn(historyOf($collected))['2026-12'], ['moved' => 0, 'new' => 0, 'correction' => 0]))
        ->toBe(['moved' => 1533220, 'new' => 300000, 'correction' => -33220]);
});

it('says nothing of a move that is still to come but what is owed then', function (): void {
    $debt = historyDebt();
    $collected = PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true)], from: '2027-02', moves: [$debt]);

    expect(array_keys(toldIn(historyOf($debt))))->toBe(['2026-10', '2026-11', '2026-12'])
        ->and(historyOf($debt)->coming()['2027-01'])->toBeGreaterThan(0)
        ->and(historyOf($debt)->coming()['2027-02'])->toBe(0)
        ->and(historyOf($collected)->months())->toBe([])
        ->and(array_key_first(historyOf($collected)->coming()))->toBe('2027-02')
        ->and(historyOf(historyLoanNamed($collected, 'Lån A'))->months())->toBe([]);
});

it('explains a collected debt as the sum of its loans', function (): void {
    $collected = PersonalHome::collected($this->sam, from: '2026-10');
    openHistoryMonths('2026-10', '2026-11', '2026-12');
    [$a, $b] = [historyLoanNamed($collected, 'Lån A'), historyLoanNamed($collected, 'Lån B')];
    $this->loans->setBalances($collected, PersonalHome::month('2026-11'), [$a->id => Money::of(4100000, 'SEK'), $b->id => Money::of(1400000, 'SEK')], [$a->id => Money::of(50000, 'SEK')]);
    [$c] = $this->loans->add($collected, PersonalHome::month('2026-12'), [new LoanDraft('Lån C', Money::of(100000, 'SEK'), '20', 10000, isNew: true)]);
    payHistory($collected, '2026-12', 250000);

    // The highest rate first: Lån C, then all that is left of 1 800 or 2 500 to Lån A and Lån B by their minimums.
    $loans = [toldIn(historyOf($a)), toldIn(historyOf($b)), toldIn(historyOf($c))];
    $whole = toldIn(historyOf($collected));
    expect($loans)->toBe([
        [
            '2026-10' => ['started' => 4000000, 'costs' => 46667, 'paid' => 140000, 'after' => 3906667],
            '2026-11' => ['before' => 3906667, 'new' => 50000, 'correction' => 143333, 'costs' => 47833, 'paid' => 140000, 'after' => 4007833],
            '2026-12' => ['before' => 4007833, 'costs' => 46758, 'paid' => 108333, 'after' => 3946258],
        ],
        [
            '2026-10' => ['started' => 1500000, 'costs' => 11250, 'paid' => 40000, 'after' => 1471250],
            '2026-11' => ['before' => 1471250, 'correction' => -71250, 'costs' => 10500, 'paid' => 40000, 'after' => 1370500],
            '2026-12' => ['before' => 1370500, 'costs' => 10279, 'paid' => 40000, 'after' => 1340779],
        ],
        ['2026-12' => ['new' => 100000, 'costs' => 1667, 'paid' => 101667]],
    ])
        ->and($whole)->toBe([
            '2026-10' => ['started' => 5500000, 'costs' => 57917, 'paid' => 180000, 'after' => 5377917],
            '2026-11' => ['before' => 5377917, 'new' => 50000, 'correction' => 72083, 'costs' => 58333, 'paid' => 180000, 'after' => 5378333],
            '2026-12' => ['before' => 5378333, 'new' => 100000, 'costs' => 58704, 'paid' => 250000, 'after' => 5287037],
        ])
        ->and(historyOf($collected)->abovePlan())->toBe(70000);

    foreach ($whole as $key => $month) {
        foreach (TOLD as $figure) {
            expect(array_sum(array_map(fn (array $loan): int => $loan[$key][$figure] ?? 0, $loans)))->toBe($month[$figure] ?? 0);
        }
    }
});

it('shows a loan that is cleared by a balance, and one brought back', function (): void {
    $collected = PersonalHome::collected($this->sam, from: '2026-09');
    $b = historyLoanNamed($collected, 'Lån B');
    $this->loans->setBalances($collected, PersonalHome::month('2026-10'), [$b->id => Money::of(0, 'SEK')]);
    $this->loans->setBalances($collected, PersonalHome::month('2026-12'), [$b->id => Money::of(200000, 'SEK')], [$b->id => Money::of(200000, 'SEK')]);

    $history = toldIn(historyOf($b));

    expect(array_keys($history))->toBe(['2026-09', '2026-10', '2026-12'])
        ->and($history['2026-10'])->toBe(['before' => $history['2026-09']['after'], 'correction' => -$history['2026-09']['after']])
        ->and($history['2026-12']['new'])->toBe(200000)
        ->and(toldIn(historyOf($collected))['2026-10']['correction'])->toBe(-$history['2026-09']['after']);
});

it('gives planned and paid too much to the collected debt and not to its loans', function (): void {
    $collected = PersonalHome::collected($this->sam, [PersonalHome::loan(balance: 100000, minimum: 10000)], PersonalHome::plan('2026-12', 60000), '2026-12');
    openHistoryMonths('2026-12');
    payHistory($collected, '2026-12', 150000);
    [$debt] = historyOf($collected)->months();
    [$loan] = historyOf(historyLoanNamed($collected, 'Lån A'))->months();

    // 1 000 with 11,67 in interest.
    expect([$debt->plannedMinor, $debt->paidMinor, $debt->overpaidMinor, $debt->byPlan])->toBe([60000, 101167, 48833, false])
        ->and([$loan->plannedMinor, $loan->paidMinor, $loan->overpaidMinor, $loan->byPlan])->toBe([101167, 101167, 0, false])
        ->and(historyOf($collected)->abovePlan())->toBe(41167)
        ->and(historyOf(historyLoanNamed($collected, 'Lån A'))->abovePlan())->toBe(0);
});

it('goes by the plan a closed month has frozen', function (): void {
    $debt = historyDebt();
    openHistoryMonths('2026-10', '2026-11', '2026-12');
    payHistory($debt, '2026-11', 80000);
    $this->months->close(historyMonthOf('2026-10'), true);
    $this->months->close(historyMonthOf('2026-11'), true);
    $debt->plans()->update(['amount_minor' => 300000]);
    $history = historyOf($debt);

    expect(eachMonth($history, fn (HistoryMonth $month): array => [$month->plannedMinor, $month->paidMinor, $month->byPlan]))->toBe([
        '2026-10' => [100000, 100000, false],
        '2026-11' => [100000, 80000, false],
        // The line is open, and the change went round the editor.
        '2026-12' => [100000, 300000, true],
    ])
        ->and($history->abovePlan())->toBe(0)
        ->and($history->belowPlan())->toEqual([PersonalHome::month('2026-11')]);
});

it('goes by the plan in a month that passes with nothing entered', function (): void {
    $debt = historyDebt(plan: PersonalHome::plan('2026-10', 100000, dueFrom: '2026-10'));
    openHistoryMonths('2026-11');

    expect(eachMonth(historyOf($debt), fn (HistoryMonth $month): array => [$month->plannedMinor, $month->paidMinor, $month->byPlan]))
        ->toBe(array_fill_keys(['2026-10', '2026-11', '2026-12'], [100000, 100000, true]));

    openHistoryMonths('2026-12');
    payHistory($debt, '2026-12', 0);

    expect(eachMonth(historyOf($debt), fn (HistoryMonth $month): bool => $month->byPlan))->toBe(['2026-10' => true, '2026-11' => true, '2026-12' => false])
        ->and(historyOf($debt)->belowPlan())->toEqual([PersonalHome::month('2026-12')]);
});

it('says by plan only where a payment is guessed', function (): void {
    $byPlan = fn (PersonalDebt|DebtLoan $entered): array => eachMonth(historyOf($entered), fn (HistoryMonth $month): bool => $month->byPlan);
    $quarterly = historyDebt(plan: PersonalHome::plan('2026-10', 300000, PaymentInterval::Quarter, '2026-12'));
    openHistoryMonths('2026-10', '2026-11', '2026-12');

    // Nothing is due before December.
    expect($byPlan($quarterly))->toBe(['2026-10' => false, '2026-11' => false, '2026-12' => true]);

    $this->months->close(historyMonthOf('2026-10'), true);
    expect(historyMonthOf('2026-10')->lines()->where('personal_debt_id', $quarterly->id)->doesntExist())->toBeTrue()
        ->and($byPlan($quarterly))->toBe(['2026-10' => false, '2026-11' => false, '2026-12' => true]);

    // These have no line in October either, as it was closed when they were added: nobody entered what is planned then.
    $late = historyDebt(name: 'Sent lån');
    $collected = PersonalHome::collected($this->sam, from: '2026-10');
    $expected = ['2026-10' => true, '2026-11' => true, '2026-12' => true];
    expect($byPlan($late))->toBe($expected)
        ->and(historyOf($late)->belowPlan())->toBe([])
        ->and(historyOf($late)->abovePlan())->toBe(0)
        ->and($byPlan($collected))->toBe($expected)
        ->and($byPlan(historyLoanNamed($collected, 'Lån A')))->toBe($expected);

    // With a line that the closed month has frozen.
    $this->months->close(historyMonthOf('2026-11'), true);
    $expected = ['2026-10' => true, '2026-11' => false, '2026-12' => true];
    expect($byPlan($collected))->toBe($expected)
        ->and($byPlan(historyLoanNamed($collected, 'Lån A')))->toBe($expected);
});

it('gives what is owed after each of the twelve months to come', function (): void {
    $debt = historyDebt(300000);
    $coming = historyOf($debt)->coming();

    // 3 000, then 2 030, 1 050,30 and 60,80 before the payments of October to January.
    expect(array_keys($coming))->toBe(['2027-01', '2027-02', '2027-03', '2027-04', '2027-05', '2027-06', '2027-07', '2027-08', '2027-09', '2027-10', '2027-11', '2027-12'])
        ->and(array_last(historyOf($debt)->months())->afterMinor)->toBe(6080)
        ->and(array_unique($coming))->toBe(['2027-01' => 0])
        ->and(historyOf(historyDebt(from: '2027-03', name: 'Nytt lån'))->coming())->toHaveCount(10)
        ->and(historyOf(historyCard())->coming()['2027-01'])->toBe(DebtForecasts::for($this->sam)->of($this->sam->personalDebts()->where('kind', DebtKind::Card)->sole())->month(PersonalHome::month('2027-02'))->owedMinor);
});

it('says nothing of the months after a debt outgrew what can be counted', function (): void {
    $debt = historyDebt(plan: PersonalHome::plan('2026-10', 0), percent: '100');
    $last = array_last(DebtForecasts::for($this->sam)->of($debt)->rows())->month;
    $this->travelTo($last->addDays(16));

    expect(array_last(historyOf($debt)->months())->month->equalTo($last))->toBeTrue()
        ->and(historyOf($debt)->coming())->toBe([]);
});

it('gives the older balances of a debt, and none of a loan alone', function (): void {
    $collected = PersonalHome::collected($this->sam, from: '2026-10');
    resolve(OlderBalances::class)->put($collected, ['2026-07' => Money::of(5700000, 'SEK'), '2026-01' => Money::of(6000000, 'SEK')]);

    expect(historyOf($collected)->older())->toBe(['2026-01' => 6000000, '2026-07' => 5700000])
        ->and(historyOf(historyLoanNamed($collected, 'Lån A'))->older())->toBe([])
        ->and(historyOf(historyDebt())->older())->toBe([])
        ->and(array_keys(toldIn(historyOf($collected))))->toBe(['2026-10', '2026-11', '2026-12']);
});

it('lists the latest 600 months', function (): void {
    $debt = historyDebt(100000000, from: '2026-10', plan: PersonalHome::plan('2026-10', 1000100));
    $this->travelTo('2077-10-17 10:00:00');
    $months = historyOf($debt)->months();

    expect($months)->toHaveCount(600)
        ->and(array_last($months)->month->format('Y-m'))->toBe('2077-10')
        ->and($months[0]->beforeMinor)->toBeGreaterThan(0);
});

it('has no history of the loan of someone else', function (): void {
    $other = User::factory()->create();
    $loan = historyLoanNamed(PersonalHome::collected($other), 'Lån A');

    historyOf($loan);
})->throws(ModelNotFoundException::class);

it('has no history of the debt of someone else', function (): void {
    historyOf(PersonalHome::debt(User::factory()->create()));
})->throws(ModelNotFoundException::class);

it('asks one question more than the forecasts, however much there is', function (): void {
    $count = function (): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $forecasts = DebtForecasts::for($this->sam);
        $before = count(DB::getQueryLog());

        foreach ($forecasts->debts() as $debt) {
            DebtHistory::of($forecasts, $debt)->months();
            $debt->loans->each(fn (DebtLoan $loan): array => DebtHistory::ofLoan($forecasts, $loan)->months());
        }

        $all = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$before, $all - $before];
    };

    $moved = historyDebt();
    PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true), PersonalHome::loan('Lån B')], from: '2026-11', moves: [$moved]);
    openHistoryMonths('2026-10');
    $few = $count();
    historyCard();
    PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true), PersonalHome::loan('Lån B'), PersonalHome::loan('Lån C')], from: '2026-12', moves: [historyDebt()]);
    openHistoryMonths('2026-11', '2026-12');

    expect($few[1])->toBe(1)->and($count())->toBe($few);
});
