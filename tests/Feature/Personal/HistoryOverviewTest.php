<?php

declare(strict_types=1);

use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtDraft;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtForecasts;
use App\Personal\Debts\DebtHistory;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtOverview;
use App\Personal\Debts\DebtRate;
use App\Personal\Debts\HistoryMonth;
use App\Personal\Debts\HistoryOverview;
use App\Personal\Debts\HistoryPoint;
use App\Personal\Debts\LoanDraft;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\OlderBalances;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\PersonalHome;

/*
 * Unless said, a debt is 12 000 at 12 %, 1 % a month, paid with 1 000 a month from October 2026: 11 120 is left after October,
 * 10 231,20 after November and 9 333,51 after December. It is December.
 */
beforeEach(function (): void {
    Http::fake(['*' => Http::response(status: 500)]);
    $this->travelTo('2026-12-17 10:00:00');

    $this->sam = PersonalHome::make()->sam;
    $this->months = resolve(PersonalMonthEditor::class);
    $this->debts = resolve(DebtEditor::class);
    $this->loans = resolve(LoanEditor::class);
});

const SUMMED = ['before', 'started', 'moved', 'new', 'correction', 'costs', 'paid', 'overpaid', 'after', 'planned'];

function owedByAll(string $name = 'Billånet', int $balance = 1200000, string $from = '2026-10', bool $isNew = false, string $currency = 'SEK', string $percent = '12', DebtKind $kind = DebtKind::Loan, int $purchases = 0): PersonalDebt
{
    $month = PersonalHome::month($from);

    return test()->debts->create(test()->sam, new DebtDraft($name, $kind, Money::of($balance, $currency), $month, new DebtRate($month, $percent, 0), PersonalHome::plan($from, purchases: $purchases), null, false, isNew: $isNew));
}

/** @param  array<string, int>  $balances */
function owedEarlier(PersonalDebt $debt, array $balances): void
{
    resolve(OlderBalances::class)->put($debt, array_map(fn (int $minor): Money => Money::of($minor, $debt->currency), $balances));
}

function payOfAll(PersonalDebt $debt, string $month, int $minor): void
{
    $now = now();
    test()->travelTo($month.'-17 10:00:00');
    $opened = PersonalMonth::query()->where('user_id', test()->sam->id)->where('month', $month.'-01')->first() ?? test()->months->open(test()->sam, PersonalHome::month($month));
    test()->travelTo($now);
    test()->months->payDebt($opened, $debt, ['amount' => Money::of($minor, $debt->currency)]);
}

function historyOfAll(): HistoryOverview
{
    return HistoryOverview::of(test()->sam);
}

/**
 * The figures of the total that are not 0, by month. Every month is held to the formula, to the month before it and to the sum
 * of its debts on the way.
 *
 * @return array<string, array<string, int>>
 */
function totalsOf(HistoryOverview $history): array
{
    $told = [];
    $before = 0;

    foreach ($history->months() ?? [] as ['total' => $total, 'debts' => $debts]) {
        $key = $total->month->format('Y-m');
        expect($total->beforeMinor)->toBe($before, $key)
            ->and($total->movedMinor)->toBe(0, $key);

        foreach ([$total, ...array_column($debts, 1)] as $month) {
            expect($month->afterMinor)->toBe($month->beforeMinor + $month->startedMinor + $month->movedMinor + $month->newMinor + $month->correctionMinor + $month->costsMinor - $month->paidMinor, $key);
        }

        foreach (SUMMED as $figure) {
            expect(array_sum(array_map(fn (HistoryMonth $month): int => $month->{$figure.'Minor'}, array_column($debts, 1))))->toBe($total->{$figure.'Minor'}, $key.' '.$figure);
            $told[$key][$figure] = $total->{$figure.'Minor'};
        }

        $before = $total->afterMinor;
        $told[$key] = array_filter($told[$key]);
    }

    return $told;
}

/**
 * The line in words: what is owed, how it is known unless it is, and who is missing.
 *
 * @return array<string, string> by month
 */
function lineOf(HistoryOverview $history, string $until = '2026-12'): array
{
    $told = [];

    foreach ($history->line() ?? [] as $point) {
        $key = $point->month->format('Y-m');

        if ($key <= $until) {
            $told[$key] = implode(' ', [$point->minor, ...$point->kind->value === 'known' ? [] : [$point->kind->value], ...$point->missing]);
        }
    }

    return $told;
}

/** @return list<string> */
function joinsOf(HistoryOverview $history): array
{
    return array_map(fn (array $join): string => $join['month']->format('Y-m').' '.$join['name'], $history->joins());
}

it('adds up the debts of each month', function (): void {
    $loan = owedByAll();
    owedByAll('Kreditkort', 500000, '2026-11', kind: DebtKind::Card, purchases: 50000);
    $history = historyOfAll();

    expect($history->currency)->toBe('SEK')
        ->and(totalsOf($history))->toBe([
            '2026-10' => ['started' => 1200000, 'costs' => 12000, 'paid' => 100000, 'after' => 1112000, 'planned' => 100000],
            '2026-11' => ['before' => 1112000, 'started' => 500000, 'new' => 50000, 'costs' => 15120, 'paid' => 200000, 'after' => 1477120, 'planned' => 200000],
            '2026-12' => ['before' => 1477120, 'new' => 50000, 'costs' => 13771, 'paid' => 200000, 'after' => 1340891, 'planned' => 200000],
        ])
        ->and(array_map(fn (array $month): array => array_map(fn (array $row): string => $row[0]->name, $month['debts']), $history->months()))->toBe([['Billånet'], ['Billånet', 'Kreditkort'], ['Billånet', 'Kreditkort']])
        // The debts are as their own pages have them.
        ->and($history->months()[2]['debts'][0][1])->toEqual(DebtHistory::of(DebtForecasts::for($this->sam), $loan)->months()[2])
        ->and(array_map(fn (array $month): bool => $month['total']->isExpected, $history->months()))->toBe([false, true, true]);
});

it('says by plan when any of the debts goes by it', function (): void {
    $first = owedByAll();
    $second = owedByAll('Studielån');
    payOfAll($first, '2026-11', 100000);
    payOfAll($first, '2026-12', 100000);
    payOfAll($second, '2026-12', 100000);

    expect(array_map(fn (array $month): bool => $month['total']->byPlan, historyOfAll()->months()))->toBe([true, true, false]);
});

it('raises the total by nothing but the difference when a debt moves', function (): void {
    $debt = owedByAll(from: '2026-12');
    $this->travelTo('2027-02-17 10:00:00');
    PersonalHome::collected($this->sam, [
        PersonalHome::loan('Lån A', 700000, '12', 10000, cameWithMove: true),
        PersonalHome::loan('Lån B', 420000, '12', 10000, cameWithMove: true),
    ], PersonalHome::plan('2027-01'), moves: [$debt]);
    $history = historyOfAll();

    expect(totalsOf($history)['2027-01'])->toBe(['before' => 1112000, 'correction' => 8000, 'costs' => 11200, 'paid' => 100000, 'after' => 1031200, 'planned' => 100000])
        ->and($history->months()[1]['total']->changeMinor())->toBe(-80800)
        ->and($history->months()[1]['debts'])->toHaveCount(2)
        ->and(array_slice(lineOf($history, '2027-02'), 0, 2))->toBe(['2026-12' => '1112000', '2027-01' => '1031200'])
        ->and(joinsOf($history))->toBe([]);
});

it('draws a straight line between older balances, and to the first balance', function (): void {
    $debt = owedByAll();
    owedEarlier($debt, ['2026-04' => 1400000, '2026-01' => 2000000]);
    $history = historyOfAll();

    expect(lineOf($history))->toBe([
        '2026-01' => '2000000',
        '2026-02' => '1800000 between',
        '2026-03' => '1600000 between',
        '2026-04' => '1400000',
        '2026-05' => '1366667 between',
        '2026-06' => '1333333 between',
        '2026-07' => '1300000 between',
        '2026-08' => '1266667 between',
        '2026-09' => '1233333 between',
        '2026-10' => '1112000',
        '2026-11' => '1023120',
        '2026-12' => '933351',
    ])
        ->and(joinsOf($history))->toBe([])
        // They are in the line only.
        ->and(array_keys(totalsOf($history)))->toBe(['2026-10', '2026-11', '2026-12'])
        ->and($history->period(null)['change'])->toBe(933351 - 1200000);
});

it('rounds half up between two older balances', function (int $first, int $last, int $between): void {
    owedEarlier(owedByAll(), ['2026-07' => $first, '2026-09' => $last]);

    expect(historyOfAll()->line()[1]->minor)->toBe($between);
})->with(['up' => [100, 101, 101], 'down' => [101, 100, 101], 'to nothing' => [1, 0, 1]]);

it('draws a collected debt towards the loans its older balances are about', function (): void {
    $card = owedByAll('Kreditkort', 300000);
    $collected = PersonalHome::collected($this->sam, [
        PersonalHome::loan('Lån A', 300000, '0', 10000, cameWithMove: true),
        PersonalHome::loan('Lån B', 600000, '0', 10000),
        new LoanDraft('Lån C', Money::of(700000, 'SEK'), '0', 10000, isNew: true),
    ], PersonalHome::plan('2026-12'), '2026-12', moves: [$card]);
    owedEarlier($collected, ['2026-08' => 1000000]);
    owedEarlier($card, ['2026-08' => 400000]);
    $line = lineOf(historyOfAll());

    // Lån B is 9 000, 8 000 and 7 000 on the way to 6 000, and the card 3 500 in September.
    expect(array_slice($line, 0, 2))->toBe(['2026-08' => '1400000', '2026-09' => '1250000 between'])
        ->and($line['2026-10'])->toBe((800000 + 203000).' between')
        ->and($line['2026-11'])->toBe((700000 + 105030).' between')
        ->and($line['2026-12'])->toBe('1500000');
});

it('names the debts that are missing until each has a figure, and marks where they join', function (): void {
    owedByAll();
    owedByAll('Studielån', from: '2026-11');
    $older = owedByAll('Kreditkort', 1000000, '2026-12');
    owedEarlier($older, ['2026-08' => 1040000, '2026-11' => 1010000]);
    $history = historyOfAll();

    expect(lineOf($history))->toBe([
        '2026-08' => '1040000 partial Billånet Studielån',
        '2026-09' => '1030000 partial Billånet Studielån',
        '2026-10' => (1112000 + 1020000).' partial Studielån',
        '2026-11' => (1023120 + 1112000 + 1010000).'',
        '2026-12' => (933351 + 1023120 + 910000).'',
    ])
        ->and(joinsOf($history))->toBe(['2026-10 Billånet', '2026-11 Studielån'])
        ->and(array_keys(totalsOf($history)))->toBe(['2026-10', '2026-11', '2026-12']);
});

it('marks where the older balances of a debt begin after the line does', function (): void {
    owedByAll(from: '2026-08');
    owedEarlier(owedByAll('Kreditkort', 1000000, '2026-12'), ['2026-10' => 1000000]);
    $history = historyOfAll();

    expect(joinsOf($history))->toBe(['2026-10 Kreditkort'])
        ->and(lineOf($history)['2026-09'])->toEndWith('partial Kreditkort')
        ->and(lineOf($history)['2026-10'])->not->toContain('partial');
});

it('never misses a debt that is new', function (): void {
    owedByAll();
    owedByAll('Soffan', 300000, '2026-12', isNew: true);
    $history = historyOfAll();

    expect(lineOf($history))->toBe(['2026-10' => '1112000', '2026-11' => '1023120', '2026-12' => (string) (933351 + 203000)])
        ->and(joinsOf($history))->toBe([])
        ->and(totalsOf($history)['2026-12']['new'])->toBe(300000);
});

it('misses a loan that is added later unless it is new', function (): void {
    $collected = PersonalHome::collected($this->sam, from: '2026-10');
    $this->loans->add($collected, PersonalHome::month('2026-12'), [PersonalHome::loan('Lån C', 100000), new LoanDraft('Lån D', Money::of(100000, 'SEK'), '9', 10000, isNew: true)]);
    $history = historyOfAll();

    expect(array_map(fn (string $told): string => mb_strstr($told, ' ') ?: '', lineOf($history)))->toBe(['2026-10' => ' partial Lån C', '2026-11' => ' partial Lån C', '2026-12' => ''])
        ->and(joinsOf($history))->toBe(['2026-12 Lån C']);
});

it('goes on with what is owed in the twelve months to come', function (): void {
    owedByAll();
    owedByAll('Studielån', from: '2027-02');
    $coming = array_slice(historyOfAll()->line(), 3);

    expect($coming)->toHaveCount(12)
        ->and(array_unique(array_map(fn (HistoryPoint $point): string => $point->kind->value, $coming)))->toBe(['coming'])
        // 9 333,51 with 93,34 in interest, less 1 000.
        ->and([$coming[0]->minor, $coming[0]->missing])->toBe([842685, ['Studielån']])
        ->and([$coming[1]->minor, $coming[1]->missing])->toBe([842685 + 8427 - 100000 + 1112000, []])
        ->and(joinsOf(historyOfAll()))->toBe(['2027-02 Studielån']);
});

it('leaves out of the headline what only began to be followed', function (): void {
    owedByAll();
    owedByAll('Kreditkort', 5000000, '2026-12', percent: '0');
    owedByAll('Soffan', 300000, '2026-12', isNew: true, percent: '0');

    expect(historyOfAll()->period(null))->toEqual(['from' => PersonalHome::month('2026-09'), 'change' => 933351 - 1200000 - 100000 + 200000])
        ->and(historyOfAll()->period(12))->toEqual(historyOfAll()->period(null))
        ->and(historyOfAll()->period(1))->toEqual(['from' => PersonalHome::month('2026-11'), 'change' => 933351 - 1023120 + 100000]);
});

it('counts a period to the month', function (): void {
    owedByAll(balance: 10000000, from: '2025-11', percent: '0');

    expect(historyOfAll()->period(12))->toEqual(['from' => PersonalHome::month('2025-12'), 'change' => -1200000])
        ->and(historyOfAll()->period(null))->toEqual(['from' => PersonalHome::month('2025-10'), 'change' => -1400000]);
});

it('adds up the costs of this year', function (): void {
    $debt = owedByAll(balance: 5000000, from: '2025-11');
    $costs = array_column(DebtHistory::of(DebtForecasts::for($this->sam), $debt)->months(), 'costsMinor');

    expect($costs)->toHaveCount(14)
        ->and(historyOfAll()->costsThisYear())->toBe(array_sum(array_slice($costs, 2)));
});

it('sets nothing off against what was paid beyond the plan', function (): void {
    $first = owedByAll();
    $second = owedByAll('Studielån');
    $euro = owedByAll('Resan', currency: 'EUR');
    PersonalHome::euro('2026-12-17', '11.0');
    payOfAll($second, '2026-10', 90000);
    payOfAll($euro, '2026-10', 90000);
    payOfAll($first, '2026-11', 150000);
    payOfAll($second, '2026-11', 20000);
    payOfAll($euro, '2026-11', 100100);

    expect(historyOfAll()->abovePlan())->toBe(50000 + 1100)
        ->and(historyOfAll()->belowPlan())->toEqual([PersonalHome::month('2026-10'), PersonalHome::month('2026-11')]);
});

it('counts other currencies at the rate of today, and holds the formula to the öre', function (): void {
    PersonalHome::euro('2026-12-17', '11.0375');
    PersonalHome::euro('2026-11-17', '99');
    owedByAll();
    $euro = owedByAll('Resan', 123457, currency: 'EUR', percent: '7.35');
    owedEarlier($euro, ['2026-08' => 133333]);
    $this->debts->setBalance($euro, PersonalHome::month('2026-12'), Money::of(77777, 'EUR'), Money::of(33333, 'EUR'));
    $history = historyOfAll();
    $totals = totalsOf($history);

    foreach (DebtHistory::of(DebtForecasts::for($this->sam), $euro)->months() as $place => $month) {
        $counted = $history->months()[$place]['debts'][1][1];

        foreach (['before', 'started', 'new', 'correction', 'paid', 'overpaid', 'after', 'planned'] as $figure) {
            expect($counted->{$figure.'Minor'})->toBe(Money::of($month->{$figure.'Minor'}, 'EUR')->multiplyBy('11.0375')->minor);
        }

        expect(abs($counted->costsMinor - Money::of($month->costsMinor, 'EUR')->multiplyBy('11.0375')->minor))->toBeLessThanOrEqual(3);
    }

    // 1 333,33 euro, and half way to 1 234,57.
    expect($totals)->toHaveCount(3)
        ->and(array_slice(lineOf($history), 0, 2))->toBe(['2026-08' => '1471663 partial Billånet', '2026-09' => '1417160 partial Billånet'])
        ->and(lineOf($history)['2026-12'])->toBe((string) $totals['2026-12']['after']);
});

it('moves debts in another currency without a trace in the total', function (): void {
    PersonalHome::euro('2026-12-17', '11.5');
    // Each leaves an odd amount, which is half an öre more; together they are not.
    $debts = [owedByAll('Resan', 1000001, '2026-11', currency: 'EUR', percent: '0'), owedByAll('Båten', 1000001, '2026-11', currency: 'EUR', percent: '0')];
    PersonalHome::collected($this->sam, [PersonalHome::loan('Lån A', 1800002, '0', 10000, 'EUR', true)], PersonalHome::plan('2026-12'), '2026-12', currency: 'EUR', moves: $debts);
    $december = historyOfAll()->months()[1]['debts'];

    expect(array_map(fn (array $row): int => $row[1]->movedMinor, $december))->toBe([-10350012, -10350012, 20700024])
        ->and(totalsOf(historyOfAll())['2026-12']['after'])->toBe(19550023);
});

it('shows nothing that lacks a debt when a rate is missing', function (): void {
    $loan = owedByAll();
    owedByAll('Resan', 100000, currency: 'EUR');
    payOfAll($loan, '2026-11', 50000);
    $history = historyOfAll();

    expect($history->currency)->toBe('SEK')
        ->and($history->months())->toBeNull()
        ->and($history->line())->toBeNull()
        ->and($history->joins())->toBeNull()
        ->and($history->period(null))->toBeNull()
        ->and($history->period(12))->toBeNull()
        ->and($history->costsThisYear())->toBeNull()
        ->and($history->abovePlan())->toBeNull()
        // It needs no rate.
        ->and($history->belowPlan())->toEqual([PersonalHome::month('2026-11')]);
});

it('asks for a missing rate once', function (): void {
    owedByAll('Resan', currency: 'EUR');
    owedByAll('Båten', currency: 'EUR');
    DB::enableQueryLog();
    historyOfAll();
    $asked = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains((string) $query['query'], 'exchange_rates'));

    expect($asked)->toHaveCount(1);
});

it('shows no total when a debt has outgrown what can be counted', function (): void {
    owedByAll('Studielån');
    $debt = PersonalHome::debt($this->sam, balance: 900000000000, from: '2026-10', plan: PersonalHome::plan('2026-10', 0), percent: '100');
    $last = array_last(DebtForecasts::for($this->sam)->of($debt)->rows())->month;
    $line = historyOfAll()->line();

    // Before December's bill, so the line ends with the last month it is known.
    expect($last->format('Y-m'))->toBe('2026-11')
        ->and(historyOfAll()->months())->toBeNull()
        ->and(historyOfAll()->costsThisYear())->toBeNull()
        ->and(array_last($line)->month->equalTo($last))->toBeTrue();
});

it('shows no total when a debt had outgrown what can be counted before it moved or ended', function (Closure $leave): void {
    owedByAll('Studielån');
    $leave();
    $history = historyOfAll();

    expect($history->months())->toBeNull()
        ->and($history->period(null))->toBeNull()
        ->and($history->costsThisYear())->toBeNull()
        ->and($history->abovePlan())->toBeNull()
        ->and(array_last($history->line())->month->format('Y-m'))->toBe('2026-10');
})->with([
    // Unknown from November.
    'moved' => [function (): void {
        $debt = PersonalHome::debt(test()->sam, balance: 900000000000, from: '2026-09', plan: PersonalHome::plan('2026-09', 0), percent: '100');
        PersonalHome::collected(test()->sam, [PersonalHome::loan(cameWithMove: true)], from: '2026-12', moves: [$debt]);
    }],
    // The editor refuses to end a card that owes, so what is stored is changed here.
    'ended' => [function (): void {
        PersonalHome::debt(test()->sam, kind: DebtKind::Card, balance: 900000000000, from: '2026-09', plan: PersonalHome::plan('2026-09', 0), percent: '100')->update(['ended_from' => '2026-12-01']);
    }],
]);

it('has months but no line when only a debt to come lacks a rate', function (): void {
    owedByAll();
    owedByAll('Resan', from: '2027-02', currency: 'EUR');
    $history = historyOfAll();

    expect($history->months())->toHaveCount(3)
        ->and($history->line())->toBeNull()
        ->and($history->joins())->toBeNull();
});

it('has an empty history without debts', function (): void {
    $history = historyOfAll();

    expect($history->currency)->toBe('SEK')
        ->and($history->months())->toBe([])
        ->and($history->line())->toBe([])
        ->and($history->joins())->toBe([])
        ->and($history->period(null))->toBeNull()
        ->and($history->costsThisYear())->toBe(0)
        ->and($history->abovePlan())->toBe(0)
        ->and($history->belowPlan())->toBe([]);
});

it('has no months yet when the only debt is still to come', function (): void {
    owedByAll(from: '2027-02');
    $history = historyOfAll();

    expect($history->months())->toBe([])
        ->and($history->period(12))->toBeNull()
        ->and($history->line()[0]->month->format('Y-m'))->toBe('2027-02')
        ->and($history->line())->toHaveCount(11);
});

it('keeps the history of debts that are paid off', function (): void {
    $debt = owedByAll(balance: 100000, from: '2026-08');
    owedEarlier($debt, ['2026-07' => 150000]);
    payOfAll($debt, '2026-08', 101000);
    owedByAll('Studielån', from: '2026-11');
    $this->debts->setBalance($this->sam->personalDebts()->where('name', 'Studielån')->sole(), PersonalHome::month('2026-12'), Money::zero('SEK'));
    $history = historyOfAll();

    expect(totalsOf($history))->toBe([
        '2026-08' => ['started' => 100000, 'costs' => 1000, 'paid' => 101000, 'planned' => 100000],
        '2026-11' => ['started' => 1200000, 'costs' => 12000, 'paid' => 100000, 'after' => 1112000, 'planned' => 100000],
        '2026-12' => ['before' => 1112000, 'correction' => -1112000],
    ])
        ->and(lineOf($history))->toBe([
            '2026-07' => '150000 partial Studielån',
            '2026-08' => '0 partial Studielån',
            '2026-09' => '0 partial Studielån',
            '2026-10' => '0 partial Studielån',
            '2026-11' => '1112000',
            '2026-12' => '0',
        ])
        ->and($history->period(1))->toEqual(['from' => PersonalHome::month('2026-11'), 'change' => -1112000]);

    // Long after, the change of the last twelve months is none.
    $this->travelTo('2028-12-17 10:00:00');
    expect(historyOfAll()->period(12))->toEqual(['from' => PersonalHome::month('2027-12'), 'change' => 0])
        ->and(historyOfAll()->months())->toHaveCount(3);
});

it('counts an ended card that still owes in every month, as the debts do', function (): void {
    $october = PersonalHome::month('2026-10');
    $card = $this->debts->create($this->sam, new DebtDraft('Kreditkort', DebtKind::Card, Money::of(500000, 'SEK'), $october, new DebtRate($october, '24', 0), PersonalHome::plan('2026-10', way: PaymentWay::Full, purchases: 50000), null, false));
    payOfAll($card, '2026-10', 500000);
    payOfAll($card, '2026-11', 50000);
    $this->debts->end($card, PersonalHome::month('2026-12'));
    // The last bill was not paid after all.
    payOfAll($card, '2026-11', 0);

    $history = historyOfAll();
    $line = array_column(array_map(fn (HistoryPoint $point): array => [$point->month->format('Y-m'), $point->minor], $history->line()), 1, 0);
    $totals = totalsOf($history);
    $left = DebtOverview::of($this->sam)->left;

    expect($left->minor)->toBe(50000)
        ->and(array_key_last($totals))->toBe('2026-12')
        ->and($totals['2026-12'])->toBe(['before' => $left->minor, 'after' => $left->minor])
        ->and($line['2026-12'])->toBe($left->minor)
        ->and($line['2027-12'])->toBe($left->minor);
});

it('counts an ended card that still owes once when it is moved', function (string $moved, array $totals, array $line): void {
    $october = PersonalHome::month('2026-10');
    $card = $this->debts->create($this->sam, new DebtDraft('Kreditkort', DebtKind::Card, Money::of(50000, 'SEK'), $october, new DebtRate($october, '18', 0), PersonalHome::plan('2026-10', way: PaymentWay::Full), null, false));
    payOfAll($card, '2026-10', 50000);
    $this->debts->end($card, PersonalHome::month('2026-11'));
    payOfAll($card, '2026-10', 0);
    $collected = PersonalHome::collected($this->sam, [PersonalHome::loan(balance: 50000, percent: '0', minimum: 1000, cameWithMove: true)], PersonalHome::plan($moved, 1000), $moved, moves: [$card]);

    if ($moved <= '2026-12') {
        // What is left is told before the payment until it is entered.
        payOfAll($collected, '2026-12', 1000);
    }

    $history = historyOfAll();
    $points = array_column(array_map(fn (HistoryPoint $point): array => [$point->month->format('Y-m'), $point->minor], $history->line()), 1, 0);

    expect(totalsOf($history))->toBe(['2026-10' => ['started' => 50000, 'after' => 50000, 'planned' => 50000], ...$totals])
        ->and(array_intersect_key($points, $line))->toBe($line)
        ->and($points['2026-12'])->toBe(DebtOverview::of($this->sam)->left->minor);
})->with([
    'the month it ends' => ['2026-11', [
        '2026-11' => ['before' => 50000, 'paid' => 1000, 'after' => 49000, 'planned' => 1000],
        '2026-12' => ['before' => 49000, 'paid' => 1000, 'after' => 48000, 'planned' => 1000],
    ], ['2026-12' => 48000, '2027-01' => 47000]],
    'a month later' => ['2026-12', [
        '2026-11' => ['before' => 50000, 'after' => 50000],
        '2026-12' => ['before' => 50000, 'paid' => 1000, 'after' => 49000, 'planned' => 1000],
    ], ['2026-12' => 49000, '2027-01' => 48000]],
    'a month to come' => ['2027-02', [
        '2026-11' => ['before' => 50000, 'after' => 50000],
        '2026-12' => ['before' => 50000, 'after' => 50000],
    ], ['2026-12' => 50000, '2027-01' => 50000, '2027-02' => 49000]],
]);

it('counts a debt that owes nothing between a pay-off and a new balance as nothing', function (): void {
    owedByAll();
    $again = owedByAll('Kreditkort', 100000, '2026-10');
    payOfAll($again, '2026-10', 101000);
    $this->debts->setBalance($again, PersonalHome::month('2026-12'), Money::of(300000, 'SEK'), Money::of(300000, 'SEK'));
    $history = historyOfAll();

    expect(totalsOf($history)['2026-11']['after'])->toBe(1023120)
        ->and(totalsOf($history)['2026-12']['new'])->toBe(300000)
        ->and($history->months()[1]['debts'])->toHaveCount(1)
        ->and(lineOf($history)['2026-11'])->toBe('1023120');
});

it('lists the latest 600 months, and draws no more', function (): void {
    owedByAll(balance: 100000000, percent: '0');
    owedEarlier($this->sam->personalDebts()->sole(), ['2026-01' => 100000000]);
    $this->travelTo('2077-10-17 10:00:00');
    $history = historyOfAll();

    expect($history->months())->toHaveCount(600)
        ->and($history->line())->toHaveCount(612)
        ->and($history->line()[0]->month->equalTo($history->months()[0]['total']->month))->toBeTrue()
        ->and($history->line()[0]->minor)->toBe($history->months()[0]['total']->afterMinor);
});

it('has nothing for someone without a household', function (): void {
    HistoryOverview::of(User::factory()->create(['household_id' => null]));
})->throws(ModelNotFoundException::class);

it('asks the same questions however much there is', function (): void {
    PersonalHome::euro('2026-12-17', '11.0');
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $history = historyOfAll();
        $history->months();
        $history->line();
        $history->period(null);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    owedByAll('Resan', currency: 'EUR');
    PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true), PersonalHome::loan('Lån B')], from: '2026-11', moves: [owedByAll()]);
    $few = $count();
    owedByAll('Båten', from: '2025-01', currency: 'EUR');
    owedEarlier(owedByAll('Kreditkort'), ['2026-01' => 1, '2026-02' => 2]);
    PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true), PersonalHome::loan('Lån B'), PersonalHome::loan('Lån C')], from: '2026-12', moves: [owedByAll()]);

    expect($count())->toBe($few);
});
