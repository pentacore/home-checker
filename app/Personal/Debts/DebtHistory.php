<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use SensitiveParameter;

/**
 * What a debt or a loan went through month by month, and why. It is worked out from the forecast, what was paid and what is
 * entered, and never stored.
 *
 * A loan of a collected debt has no plan of its own, as there is one payment for them all: planned is its share of what was
 * paid, so alone it is never above or below a plan, and what was paid too much is only on the debt. It has all of its first
 * balance as moved when it came with a move; what differs from what the old debts owed is a correction on the debt alone.
 */
final readonly class DebtHistory
{
    /** The most months listed; the latest are kept. */
    public const int MAX_MONTHS = 600;

    /** How many months after the present one are told from the forecast. */
    public const int MONTHS_TO_COME = 12;

    /**
     * @param  list<HistoryMonth>  $months  up to the present one
     * @param  array<string, int>  $coming  by month (`Y-m`)
     * @param  array<string, int>  $older  by month (`Y-m`)
     */
    private function __construct(
        #[SensitiveParameter] private array $months,
        #[SensitiveParameter] private array $coming,
        #[SensitiveParameter] private array $older,
    ) {}

    /**
     * The history of one debt, by what is stored about it and not by the model given.
     *
     * @throws ModelNotFoundException when it is none of the debts
     */
    public static function of(DebtForecasts $forecasts, PersonalDebt $debt): self
    {
        $stored = self::stored($forecasts, $debt->id);

        return self::from($forecasts, $stored, self::monthsOf($forecasts, $stored), $forecasts->olderBalancesOf($stored));
    }

    /**
     * The history of one loan of a collected debt. The older balances are those of the debt.
     *
     * @throws ModelNotFoundException when none of the debts has the loan
     */
    public static function ofLoan(DebtForecasts $forecasts, DebtLoan $loan): self
    {
        $debt = self::stored($forecasts, $loan->personal_debt_id);
        $stored = $debt->loans->find($loan->id) ?? throw new ModelNotFoundException()->setModel(DebtLoan::class);

        return self::from($forecasts, $debt, self::monthsOfLoan($forecasts, $debt, $stored), []);
    }

    /**
     * Every month in which something was owed, happened or was paid, up to the present one and the earliest first, but no more
     * than the latest `MAX_MONTHS`. A month that is left out after the first one owed nothing.
     *
     * @return list<HistoryMonth>
     */
    public function months(): array
    {
        return array_slice($this->months, -self::MAX_MONTHS);
    }

    /**
     * What is owed after each of the next 12 months by the forecast, by month (`Y-m`): 0 once it is paid off or has moved. The
     * months before it starts are left out, and those in which it has outgrown what can be counted.
     *
     * @return array<string, int>
     */
    public function coming(): array
    {
        return $this->coming;
    }

    /**
     * What was owed before it was followed, by month (`Y-m`), the earliest first.
     *
     * @return array<string, int>
     */
    public function older(): array
    {
        return $this->older;
    }

    /**
     * What was paid beyond the plan since the start. The months below the plan are not set off against it.
     */
    public function abovePlan(): int
    {
        return array_sum(array_map(fn (HistoryMonth $month): int => $month->abovePlanMinor(), $this->months));
    }

    /**
     * @return list<CarbonImmutable> the months in which less was paid than planned, the earliest first
     */
    public function belowPlan(): array
    {
        return array_values(array_map(fn (HistoryMonth $month): CarbonImmutable => $month->month, array_filter($this->months, fn (HistoryMonth $month): bool => $month->isBelowPlan())));
    }

    /**
     * @throws ModelNotFoundException
     */
    private static function stored(DebtForecasts $forecasts, string $id): PersonalDebt
    {
        return array_find($forecasts->debts(), fn (PersonalDebt $debt): bool => $debt->id === $id) ?? throw new ModelNotFoundException()->setModel(PersonalDebt::class);
    }

    /**
     * @param  array<string, HistoryMonth>  $months  by month (`Y-m`), up to the last one to come
     * @param  array<string, int>  $older
     */
    private static function from(DebtForecasts $forecasts, PersonalDebt $debt, #[SensitiveParameter] array $months, #[SensitiveParameter] array $older): self
    {
        $present = $forecasts->now->startOfMonth();
        $listed = $debt->kind->isCard() ? array_values($months) : self::withoutIdle(array_values($months));
        $coming = [];
        $last = null;

        foreach ($months as $month) {
            if ($month->month <= $present) {
                $last = $month;
            }
        }

        for ($ahead = 1; $ahead <= self::MONTHS_TO_COME; $ahead++) {
            $month = $present->addMonths($ahead);
            $last = $months[$month->format('Y-m')] ?? $last;

            if ($last instanceof HistoryMonth && ! $forecasts->isUnknownIn($debt, $month)) {
                $coming[$month->format('Y-m')] = $last->afterMinor;
            }
        }

        return new self(array_values(array_filter($listed, fn (HistoryMonth $month): bool => $month->month <= $present)), $coming, $older);
    }

    /**
     * Leaves out the months in which a debt that was paid off owed nothing and nothing happened, but not one that waits for
     * nothing but its interest to fall due.
     *
     * @param  list<HistoryMonth>  $months
     * @return list<HistoryMonth>
     */
    private static function withoutIdle(#[SensitiveParameter] array $months): array
    {
        $listed = [];
        $next = null;

        for ($place = count($months) - 1; $place >= 0; $place--) {
            $month = $months[$place];
            $isIdle = $place > 0 && $month->beforeMinor === 0 && $month->afterMinor === 0 && $month->movedMinor === 0
                && $month->newMinor === 0 && $month->correctionMinor === 0 && $month->paidMinor === 0 && $month->overpaidMinor === 0;

            if (! $isIdle) {
                $next = $month;
            }

            if (! $isIdle || ($next instanceof HistoryMonth && $next->costsMinor > 0 && $next->newMinor === 0 && $next->correctionMinor === 0)) {
                $listed[] = $month;
            }
        }

        return array_reverse($listed);
    }

    /**
     * Every month of a debt from its first one, none left out, up to the last one to come; and after its end the one it moved
     * in, those in which something was paid all the same, and every month of a card that ended and still owes.
     *
     * @return array<string, HistoryMonth> by month (`Y-m`)
     */
    private static function monthsOf(DebtForecasts $forecasts, PersonalDebt $debt): array
    {
        $months = match (true) {
            $debt->kind->isCard() => self::monthsOfCard($forecasts, $debt),
            $debt->kind === DebtKind::Collected => self::monthsOfCollected($forecasts, $debt),
            default => self::monthsOfPlain($forecasts, $debt),
        };
        $last = array_last($months);

        if (! $last instanceof HistoryMonth) {
            return [];
        }

        $owed = $last->afterMinor;

        if ($debt->moved_from instanceof CarbonImmutable && $debt->moved_from <= self::horizon($forecasts) && $forecasts->of($debt)->outcome === DebtOutcome::Moved) {
            $months[$debt->moved_from->format('Y-m')] = new HistoryMonth(
                month: $debt->moved_from,
                beforeMinor: $owed,
                startedMinor: 0,
                movedMinor: -$owed,
                newMinor: 0,
                correctionMinor: 0,
                costsMinor: 0,
                paidMinor: 0,
                overpaidMinor: 0,
                afterMinor: 0,
                plannedMinor: 0,
                byPlan: false,
                isExpected: false,
            );
            $owed = 0;
        }

        foreach ($forecasts->paidOn($debt) as $key => $paid) {
            $month = CarbonImmutable::parse($key.'-01');

            if ($paid > 0 && $month > $last->month && ! isset($months[$key]) && ! $forecasts->isUnknownIn($debt, $month)) {
                $months[$key] = new HistoryMonth(
                    month: $month,
                    beforeMinor: $owed,
                    startedMinor: 0,
                    movedMinor: 0,
                    newMinor: 0,
                    correctionMinor: 0,
                    costsMinor: 0,
                    paidMinor: 0,
                    overpaidMinor: $paid,
                    afterMinor: $owed,
                    plannedMinor: $forecasts->plannedOn($debt)[$key] ?? 0,
                    byPlan: false,
                    isExpected: false,
                );
            }
        }

        // What is left on an ended card stays, and nothing more is known to happen to it.
        if ($owed > 0 && $debt->ended_from?->equalTo($last->month->addMonth()) === true) {
            for ($month = $debt->ended_from; $month <= self::horizon($forecasts); $month = $month->addMonth()) {
                $months[$month->format('Y-m')] ??= new HistoryMonth(
                    month: $month,
                    beforeMinor: $owed,
                    startedMinor: 0,
                    movedMinor: 0,
                    newMinor: 0,
                    correctionMinor: 0,
                    costsMinor: 0,
                    paidMinor: 0,
                    overpaidMinor: 0,
                    afterMinor: $owed,
                    plannedMinor: 0,
                    byPlan: false,
                    isExpected: false,
                );
            }
        }

        ksort($months);

        return $months;
    }

    /**
     * @return array<string, HistoryMonth>
     */
    private static function monthsOfPlain(DebtForecasts $forecasts, PersonalDebt $debt): array
    {
        $months = [];
        $before = 0;

        foreach (self::rows($forecasts, $debt) as $key => $row) {
            [$new, $correction] = $months === [] ? [0, 0] : self::difference($row->owedMinor - $before, $debt->balances, $row->month);
            $first = $months === [] ? $row->owedMinor : 0;
            $months[$key] = self::month(
                $forecasts,
                $debt,
                $row,
                $before,
                started: $debt->is_new ? 0 : $first,
                new: $new + ($debt->is_new ? $first : 0),
                correction: $correction,
                costs: $row->interestMinor + $row->feeMinor,
                after: $row->leftMinor,
            );
            $before = $row->leftMinor;
        }

        return $months;
    }

    /**
     * A month of a card ends with the next bill: the one entered, or else what was left with interest, fee and the expected
     * purchases. After the last month of an ended card there is none.
     *
     * @return array<string, HistoryMonth>
     */
    private static function monthsOfCard(DebtForecasts $forecasts, PersonalDebt $debt): array
    {
        $bills = $debt->terms()->balances;
        $months = [];
        $before = 0;

        foreach (self::rows($forecasts, $debt) as $key => $row) {
            $next = $row->month->addMonth();
            $isLast = $debt->ended_from?->isSameMonth($next) === true;
            $costs = $isLast ? 0 : $row->interestMinor + $row->feeMinor;
            $bill = $isLast ? null : $bills[$next->format('Y-m')] ?? null;
            $bought = match (true) {
                $isLast => 0,
                $bill === null => $debt->planIn($row->month)->purchases_minor,
                default => $bill - $row->leftMinor - $costs,
            };
            $first = $months === [] ? $row->owedMinor : 0;
            $after = $row->leftMinor + $costs + $bought;
            $months[$key] = self::month(
                $forecasts,
                $debt,
                $row,
                $before,
                started: $debt->is_new ? 0 : $first,
                new: max(0, $bought) + ($debt->is_new ? $first : 0),
                correction: min(0, $bought),
                costs: $costs,
                after: $after,
                isExpected: ! $isLast && $bill === null,
            );
            $before = $after;
        }

        return $months;
    }

    /**
     * The sum of the loans, but for what moved: that is what the old debts owed.
     *
     * @return array<string, HistoryMonth>
     */
    private static function monthsOfCollected(DebtForecasts $forecasts, PersonalDebt $debt): array
    {
        $loans = array_map(fn (DebtLoan $loan): array => self::monthsOfLoan($forecasts, $debt, $loan), array_values($debt->loans->all()));
        $moved = self::movedInto($forecasts, $debt);
        $months = [];
        $before = 0;

        foreach (self::rows($forecasts, $debt) as $key => $row) {
            $started = 0;
            $new = 0;
            $correction = 0;
            foreach (array_column($loans, $key) as $loan) {
                $started += $loan->startedMinor;
                $new += $loan->newMinor;
                $correction += $loan->correctionMinor + $loan->movedMinor;
            }

            $months[$key] = self::month(
                $forecasts,
                $debt,
                $row,
                $before,
                started: $started,
                new: $new,
                correction: $correction - ($moved[$key] ?? 0),
                costs: $row->interestMinor + $row->feeMinor,
                after: $row->leftMinor,
                moved: $moved[$key] ?? 0,
            );
            $before = $row->leftMinor;
        }

        return $months;
    }

    /**
     * Every month of a loan from its first one, for as long as the debt has any.
     *
     * @return array<string, HistoryMonth> by month (`Y-m`)
     */
    private static function monthsOfLoan(DebtForecasts $forecasts, PersonalDebt $debt, DebtLoan $loan): array
    {
        $balances = $loan->toLoanTerms()->balances;
        $months = [];
        $before = 0;

        foreach (self::rows($forecasts, $debt) as $key => $row) {
            if ($months === [] && ! isset($balances[$key])) {
                continue;
            }

            $owed = $balances[$key] ?? $before;
            [$new, $correction] = $months === [] ? [0, 0] : self::difference($owed - $before, $loan->balances, $row->month);
            $first = $months === [] ? $owed : 0;
            // It has none in a month in which it owes nothing.
            $share = $forecasts->loans($debt)->loanIn($loan->id, $row->month);
            $months[$key] = new HistoryMonth(
                month: $row->month,
                beforeMinor: $before,
                startedMinor: $loan->is_new || $loan->came_with_move ? 0 : $first,
                movedMinor: $loan->came_with_move ? $first : 0,
                newMinor: $new + ($loan->is_new ? $first : 0),
                correctionMinor: $correction,
                costsMinor: $share->interestMinor ?? 0,
                paidMinor: $share->paidMinor ?? 0,
                overpaidMinor: 0,
                afterMinor: $share->leftMinor ?? 0,
                plannedMinor: $share->paidMinor ?? 0,
                byPlan: self::goesByPlan($forecasts, $debt, $row->month, $share->paidMinor ?? 0),
                isExpected: false,
            );
            $before = $share->leftMinor ?? 0;
        }

        return $months;
    }

    /**
     * What the debts that moved into a collected one owed when they left.
     *
     * @return array<string, int> by month (`Y-m`)
     */
    private static function movedInto(DebtForecasts $forecasts, PersonalDebt $collected): array
    {
        $moved = [];

        foreach ($forecasts->debts() as $debt) {
            if ($debt->moved_to_id === $collected->id && $debt->moved_from instanceof CarbonImmutable) {
                $key = $debt->moved_from->format('Y-m');
                $moved[$key] = ($moved[$key] ?? 0) - (self::monthsOf($forecasts, $debt)[$key]->movedMinor ?? 0);
            }
        }

        return $moved;
    }

    /**
     * How a balance differs from what was calculated: what the person said was borrowed is new, as far as it is above.
     * Without a balance in the month there is nothing to explain a difference, and none is made up.
     *
     * @param  iterable<PersonalDebtBalance|DebtLoanBalance>  $balances
     * @return array{int, int} what is new, and the correction
     */
    private static function difference(#[SensitiveParameter] int $minor, #[SensitiveParameter] iterable $balances, CarbonImmutable $month): array
    {
        foreach ($balances as $balance) {
            if ($balance->month->equalTo($month)) {
                $new = min($balance->borrowed_minor, max(0, $minor));

                return [$new, $minor - $new];
            }
        }

        return [0, 0];
    }

    /**
     * Whether a payment is only guessed by the plan. In a closed month it is when the debt has no line in it: nobody entered
     * anything then. One with a line is as it was closed.
     */
    private static function goesByPlan(DebtForecasts $forecasts, PersonalDebt $debt, CarbonImmutable $month, #[SensitiveParameter] int $plannedMinor): bool
    {
        return $plannedMinor > 0 && ! isset($forecasts->paidOn($debt)[$month->format('Y-m')]);
    }

    private static function month(
        DebtForecasts $forecasts,
        PersonalDebt $debt,
        #[SensitiveParameter] DebtMonth $row,
        #[SensitiveParameter] int $before,
        #[SensitiveParameter] int $started,
        #[SensitiveParameter] int $new,
        #[SensitiveParameter] int $correction,
        #[SensitiveParameter] int $costs,
        #[SensitiveParameter] int $after,
        #[SensitiveParameter] int $moved = 0,
        bool $isExpected = false,
    ): HistoryMonth {
        $key = $row->month->format('Y-m');
        $paid = $forecasts->paidOn($debt)[$key] ?? 0;

        return new HistoryMonth(
            month: $row->month,
            beforeMinor: $before,
            startedMinor: $started,
            movedMinor: $moved,
            newMinor: $new,
            correctionMinor: $correction,
            costsMinor: $costs,
            paidMinor: $row->paidMinor,
            overpaidMinor: max(0, $paid - $row->paidMinor),
            afterMinor: $after,
            plannedMinor: $forecasts->plannedOn($debt)[$key] ?? $row->plannedMinor,
            byPlan: self::goesByPlan($forecasts, $debt, $row->month, $row->plannedMinor),
            isExpected: $isExpected,
        );
    }

    /**
     * The months of the forecast up to the last one to come.
     *
     * @return array<string, DebtMonth> by month (`Y-m`)
     */
    private static function rows(DebtForecasts $forecasts, PersonalDebt $debt): array
    {
        $horizon = self::horizon($forecasts);
        $rows = [];

        foreach ($forecasts->of($debt)->rows() as $row) {
            if ($row->month > $horizon) {
                break;
            }

            $rows[$row->month->format('Y-m')] = $row;
        }

        return $rows;
    }

    private static function horizon(DebtForecasts $forecasts): CarbonImmutable
    {
        return $forecasts->now->startOfMonth()->addMonths(self::MONTHS_TO_COME);
    }
}
