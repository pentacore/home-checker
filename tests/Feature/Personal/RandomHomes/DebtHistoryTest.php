<?php

declare(strict_types=1);

use App\Money\Money;
use App\Personal\Debts\DebtForecasts;
use App\Personal\Debts\DebtHistory;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\DebtOverview;
use App\Personal\Debts\HistoryMonth;
use App\Personal\Debts\HistoryOverview;
use App\Personal\Debts\HistoryPoint;
use App\Personal\Debts\LoanMonth;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PaymentInterval;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\PersonalHome;
use Tests\Support\RandomDebts;
use Tests\Support\RandomHome;

const HISTORY_TERMS = ['started', 'moved', 'new', 'correction', 'costs', 'paid', 'overpaid'];

/**
 * Holds every month to the formula, and to the month before it.
 *
 * @return array<string, HistoryMonth> by month
 */
function heldToFormula(DebtHistory $history, string $told): array
{
    $before = 0;
    $months = [];

    foreach ($history->months() as $month) {
        $key = $month->month->format('Y-m');
        $at = $told.' '.$key;
        $change = $month->newMinor + $month->correctionMinor + $month->costsMinor - $month->paidMinor;
        expect($month->beforeMinor)->toBe($before, $at)
            ->and($month->afterMinor)->toBe($before + $month->startedMinor + $month->movedMinor + $change, $at)
            ->and($month->changeMinor())->toBe($change, $at)
            ->and(min($month->startedMinor, $month->newMinor, $month->costsMinor, $month->paidMinor, $month->overpaidMinor, $month->afterMinor))->toBeGreaterThanOrEqual(0, $at);
        $before = $month->afterMinor;
        $months[$key] = $month;
    }

    return $months;
}

/**
 * Holds the months of a debt to what the forecast and the entries say, so that no term is what happened to be left over.
 *
 * @param  array<string, HistoryMonth>  $months
 */
function heldToFacts(DebtForecasts $forecasts, PersonalDebt $debt, array $months, string $told): void
{
    $balances = $debt->balances->concat($debt->loans->flatMap->balances)->map(fn ($balance): string => $balance->month->format('Y-m'))->all();

    foreach ($months as $key => $month) {
        $at = $told.' '.$key;
        $row = $forecasts->of($debt)->month($month->month);

        if (! $row instanceof DebtMonth) {
            // The month it moved in, a payment on a debt that was paid off, or one of a card that ended and still owes.
            $isCarried = $debt->ended_from?->lessThanOrEqualTo($month->month) === true && $month->afterMinor === owedAfter($forecasts, $debt, $month->month);
            expect($debt->isMovedIn($month->month) || $month->overpaidMinor > 0 || $isCarried)->toBeTrue($at)
                ->and([$month->paidMinor, $month->newMinor, $month->correctionMinor, $month->costsMinor])->toBe([0, 0, 0, 0], $at);

            continue;
        }

        $next = $debt->kind->isCard() ? $forecasts->of($debt)->month($month->month->addMonth()) : null;
        $counted = $forecasts->countedIn($debt, $month->month)->minor;
        // The bill after the last month of a card is only known to be expected, unless it ended.
        $isEnded = $debt->ended_from?->isSameMonth($month->month->addMonth()) === true;
        $after = $debt->kind->isCard() && ! $isEnded ? $next->owedMinor ?? $month->afterMinor : $row->leftMinor;
        expect($month->afterMinor)->toBe($after, $at)
            ->and($month->paidMinor)->toBe($row->paidMinor, $at)
            ->and($month->paidMinor + $month->overpaidMinor)->toBe(max($counted, $row->paidMinor), $at)
            ->and($month->costsMinor)->toBe($isEnded ? 0 : $row->interestMinor + $row->feeMinor, $at);

        if (! $debt->kind->isCard()) {
            $borrowed = $debt->balances->concat($debt->loans->flatMap->balances)->filter(fn ($balance): bool => $balance->month->equalTo($month->month))->sum('borrowed_minor');
            $new = $debt->loans->filter(fn (DebtLoan $loan): bool => $loan->is_new && $loan->startsFrom()->equalTo($month->month))->sum(fn (DebtLoan $loan): int => $loan->balances->firstOrFail()->balance_minor);
            $new += $debt->is_new && $key === array_key_first($months) ? $row->owedMinor : 0;
            expect($month->newMinor)->toBeLessThanOrEqual($borrowed + $new, $at)->toBeGreaterThanOrEqual($new, $at);
        }

        if ($month->byPlan) {
            expect($month->plannedMinor)->toBeGreaterThan(0, $at)
                ->and($month->paidMinor + $month->overpaidMinor)->toBe($month->plannedMinor, $at);
        }

        if ($month->correctionMinor !== 0) {
            expect($balances)->toContain($debt->kind->isCard() ? $month->month->addMonth()->format('Y-m') : $key);
        }
    }
}

/**
 * What is owed after a month by the forecast alone: for a card the next bill, or what is left when it gets no more of them.
 */
function owedAfter(DebtForecasts $forecasts, PersonalDebt $debt, CarbonImmutable $month): int
{
    $forecast = $forecasts->of($debt);
    $row = $forecast->month($month);

    if (! $row instanceof DebtMonth) {
        return $month < $debt->firstMonth() || $debt->isMovedIn($month) ? 0 : array_last($forecast->rows())->leftMinor ?? 0;
    }

    if (! $debt->kind->isCard() || $debt->ended_from?->equalTo($month->addMonth()) === true) {
        return $row->leftMinor;
    }

    return $forecast->month($month->addMonth())->owedMinor ?? $row->leftMinor + $row->interestMinor + $row->feeMinor + $debt->planIn($month)->purchases_minor;
}

/**
 * Holds the history of all debts to the sum of theirs: of each figure as it is in the currency of the household, and else of
 * what is owed at the rate of today.
 */
function heldToDebts(DebtForecasts $forecasts, HistoryOverview $all, string $told): void
{
    $histories = [];

    foreach ($forecasts->debts() as $debt) {
        foreach (DebtHistory::of($forecasts, $debt)->months() as $month) {
            $histories[$month->month->format('Y-m')][$debt->id] = $month;
        }
    }

    $present = $forecasts->now->startOfMonth();
    $owed = array_map(function (PersonalDebt $debt) use ($forecasts, $all, $present): int {
        $minor = owedAfter($forecasts, $debt, $present);

        return $debt->currency === $all->currency ? $minor : Money::of($minor, $debt->currency)->multiplyBy('11.2345')->minor;
    }, $forecasts->debts());
    $before = 0;
    $months = $all->months();
    $line = array_column(array_map(fn (HistoryPoint $point): array => [$point->month->format('Y-m'), $point->minor], $all->line()), 1, 0);
    expect(count($months))->toBe(count($histories), $told)
        ->and($line[$present->format('Y-m')])->toBe(array_sum($owed), $told.' now');

    foreach ($months as ['total' => $total, 'debts' => $debts]) {
        $key = $total->month->format('Y-m');
        $at = $told.' in all '.$key;
        expect($total->beforeMinor)->toBe($before, $at)
            ->and($total->movedMinor)->toBe(0, $at)
            ->and($total->afterMinor)->toBe($before + $total->startedMinor + $total->newMinor + $total->correctionMinor + $total->costsMinor - $total->paidMinor, $at)
            ->and($line[$key])->toBe($total->afterMinor, $at)
            ->and(array_map(fn (array $row): string => $row[0]->id, $debts))->toEqualCanonicalizing(array_keys($histories[$key]), $at);
        $before = $total->afterMinor;

        foreach (['before', ...HISTORY_TERMS, 'after', 'planned'] as $figure) {
            $sum = 0;

            foreach ($debts as [$debt, $month]) {
                $own = $histories[$key][$debt->id]->{$figure.'Minor'};
                $sum += $month->{$figure.'Minor'};

                if ($debt->currency === $all->currency || $figure !== 'costs') {
                    expect($month->{$figure.'Minor'})->toBe($debt->currency === $all->currency ? $own : Money::of($own, $debt->currency)->multiplyBy('11.2345')->minor, $at.' '.$figure);
                }
            }

            expect($total->{$figure.'Minor'})->toBe($sum, $at.' '.$figure);
        }
    }
}

it('holds the formula in every home made at random', function (): void {
    $seen = array_fill_keys([...HISTORY_TERMS, 'left by a move', 'corrected down', 'expected', 'by the plan', 'above the plan', 'below the plan', 'collected', 'quarterly', 'ended', 'ended and owes', 'moved after its end', 'left', 'loan'], 0);

    foreach (range(1, 25) as $seed) {
        DB::beginTransaction();
        $owner = RandomHome::make($seed)->owner;
        RandomDebts::addTo($owner, $seed);
        $forecasts = DebtForecasts::for($owner);
        $moved = 0;

        foreach ($forecasts->debts() as $debt) {
            $told = 'Seed '.$seed.' '.$debt->name;
            $history = DebtHistory::of($forecasts, $debt);
            $months = heldToFormula($history, $told);
            heldToFacts($forecasts, $debt, $months, $told);
            $moved += array_sum(array_map(fn (HistoryMonth $month): int => $month->movedMinor, $months));
            $loans = $debt->loans->map(fn ($loan): array => heldToFormula(DebtHistory::ofLoan($forecasts, $loan), $told.' '.$loan->name))->all();

            foreach ($debt->kind === DebtKind::Collected ? $months : [] as $key => $month) {
                $sum = fn (string $figure): int => array_sum(array_map(fn (array $loan): int => ($loan[$key] ?? null)?->{$figure.'Minor'} ?? 0, $loans));
                expect($sum('moved') + $sum('correction'))->toBe($month->movedMinor + $month->correctionMinor, $told.' '.$key);

                foreach (['before', 'started', 'new', 'costs', 'paid', 'after'] as $figure) {
                    expect($sum($figure))->toBe($month->{$figure.'Minor'}, $told.' '.$key.' '.$figure);
                }

                foreach ($debt->loans as $loan) {
                    $seen['loan'] += $forecasts->loans($debt)->loanIn($loan->id, $month->month) instanceof LoanMonth ? 1 : 0;
                }
            }

            foreach ($months as $month) {
                foreach (HISTORY_TERMS as $term) {
                    $seen[$term] += $month->{$term.'Minor'} > 0 ? 1 : 0;
                }

                $seen['left by a move'] += $month->movedMinor < 0 ? 1 : 0;
                $seen['corrected down'] += $month->correctionMinor < 0 ? 1 : 0;
                $seen['expected'] += $month->isExpected ? 1 : 0;
                $seen['by the plan'] += $month->byPlan ? 1 : 0;
                $seen['above the plan'] += $month->abovePlanMinor() > 0 ? 1 : 0;
                $seen['below the plan'] += $month->isBelowPlan() ? 1 : 0;
            }

            $seen['collected'] += $debt->kind === DebtKind::Collected ? 1 : 0;
            $seen['quarterly'] += $debt->plans->contains('interval', PaymentInterval::Quarter) ? 1 : 0;
            $seen['ended and owes'] += $debt->ended_from?->isPast() && owedAfter($forecasts, $debt, $forecasts->now->startOfMonth()) > 0 ? 1 : 0;
            $seen['moved after its end'] += $debt->ended_from instanceof CarbonImmutable && $debt->moved_from?->greaterThan($debt->ended_from) === true && array_any($months, fn (HistoryMonth $month): bool => $month->movedMinor < 0) ? 1 : 0;
            $seen['ended'] += $debt->ended_from?->isPast() ? 1 : 0;
        }

        PersonalHome::euro(now()->toDateString(), '11.2345');
        heldToDebts($forecasts, HistoryOverview::of($owner), 'Seed '.$seed);

        // What leaves one debt comes into another.
        expect($moved)->toBe(0, 'Seed '.$seed);

        // In the next month, before its payment, what is left is what is owed after this one. A debt that starts then has a balance
        // of its own, which may be another than that of those it took over.
        if (! array_any($forecasts->debts(), fn (PersonalDebt $debt): bool => $debt->firstMonth()->isFuture())) {
            $present = $forecasts->now->format('Y-m');
            $this->travelTo($forecasts->now->addMonth());
            PersonalHome::euro(now()->toDateString(), '11.2345');
            $point = array_find(HistoryOverview::of($owner)->line(), fn (HistoryPoint $point): bool => $point->month->format('Y-m') === $present);
            expect($point->minor)->toBe(DebtOverview::of($owner)->left->minor, 'Seed '.$seed.' left');
            $seen['left']++;
        }

        DB::rollBack();
    }

    expect(min($seen))->toBeGreaterThan(5, json_encode($seen, JSON_THROW_ON_ERROR));
});
