<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Currency\CurrencyConverter;
use App\Models\User;
use App\Money\Money;
use App\Personal\PersonalRates;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use SensitiveParameter;

/**
 * What all debts of one person went through together, those that are paid off or moved too: the sum of the debts, never of the
 * loans in them, so that a move cancels out.
 *
 * All is in the currency of the household at the rates of today, also what happened long ago. When a rate is missing, or a
 * debt has outgrown what can be counted, there is no sum that lacks it: `months()`, `period()`, `costsThisYear()` and
 * `abovePlan()` are null. Without a rate there is no line either; one that lacks only the outgrown debt ends before that.
 * `belowPlan()` needs no sum, so it is always there.
 */
final readonly class HistoryOverview
{
    /**
     * @param  list<array{total: HistoryMonth, debts: list<array{PersonalDebt, HistoryMonth}>}>|null  $months
     * @param  list<CarbonImmutable>  $belowPlan
     */
    private function __construct(
        public string $currency,
        private CarbonImmutable $present,
        #[SensitiveParameter] private ?array $months,
        private ?HistoryLine $line,
        #[SensitiveParameter] private ?int $abovePlan,
        #[SensitiveParameter] private array $belowPlan,
    ) {}

    /**
     * @throws ModelNotFoundException when the owner belongs to no household
     */
    public static function of(User $owner): self
    {
        $currency = $owner->householdOrFail()->base_currency;
        $rates = new PersonalRates(resolve(CurrencyConverter::class));
        $forecasts = DebtForecasts::for($owner);
        $histories = [];

        foreach ($forecasts->debts() as $debt) {
            $histories[$debt->id] = DebtHistory::of($forecasts, $debt);
        }

        $months = self::added($forecasts, $histories, $rates, $currency);

        return new self(
            $currency,
            $forecasts->now->startOfMonth(),
            $months,
            HistoryLine::of($forecasts, $histories, $rates, $currency),
            $months === null ? null : self::sumAbovePlan($forecasts, $histories, $rates, $currency),
            self::allBelowPlan($histories),
        );
    }

    /**
     * Every month in which any debt has something in its history, the earliest first and no more than the latest
     * `DebtHistory::MAX_MONTHS`, with the debts that have, in the order they were made. A month that is left out after the first
     * one owed nothing.
     *
     * The total is by plan, or expected, when any of its debts is. What is above or below the plan is not to be read from it:
     * that would set the debts off against each other.
     *
     * @return list<array{total: HistoryMonth, debts: list<array{PersonalDebt, HistoryMonth}>}>|null
     */
    public function months(): ?array
    {
        return $this->months;
    }

    /**
     * @return list<HistoryPoint> one for every month, from the first one with a figure of any debt to the last one to come
     */
    public function line(): array
    {
        return $this->line->points ?? [];
    }

    /**
     * Where the line rises only because a debt, or a loan that is added to a collected one, gets its first figure.
     *
     * @return list<array{month: CarbonImmutable, name: string}> the earliest first
     */
    public function joins(): array
    {
        return $this->line->joins ?? [];
    }

    /**
     * How much more is owed after the present month than after the month `from`, but for what only began to be followed in
     * between.
     *
     * @param  int|null  $months  how many, the present one with them; null for all that are listed
     * @return array{from: CarbonImmutable, change: int}|null null also when no month is listed
     */
    public function period(?int $months): ?array
    {
        if ($this->months === null || $this->months === []) {
            return null;
        }

        $first = $this->months[0]['total']->month;
        $first = $months === null ? $first : max($first, $this->present->subMonths($months - 1));

        $change = 0;

        foreach ($this->months as ['total' => $total]) {
            $change += $total->month >= $first ? $total->changeMinor() : 0;
        }

        return ['from' => $first->subMonth(), 'change' => $change];
    }

    /**
     * Interest and fees from January up to the present month.
     */
    public function costsThisYear(): ?int
    {
        if ($this->months === null) {
            return null;
        }

        $costs = 0;

        foreach ($this->months as ['total' => $total]) {
            $costs += $total->month->year === $this->present->year ? $total->costsMinor : 0;
        }

        return $costs;
    }

    /**
     * What was paid beyond the plan on any debt since the start. Nothing is set off against it, neither another month nor
     * another debt.
     */
    public function abovePlan(): ?int
    {
        return $this->abovePlan;
    }

    /**
     * @return list<CarbonImmutable> the months in which less was paid than planned on any debt, the earliest first
     */
    public function belowPlan(): array
    {
        return $this->belowPlan;
    }

    /**
     * @param  array<string, DebtHistory>  $histories  by debt id
     * @return list<array{total: HistoryMonth, debts: list<array{PersonalDebt, HistoryMonth}>}>|null
     */
    private static function added(DebtForecasts $forecasts, #[SensitiveParameter] array $histories, PersonalRates $rates, string $currency): ?array
    {
        $rows = [];
        $movedInto = [];
        $debts = $forecasts->debts();

        // Those that moved first, as what they left with is what comes into the collected debt, to the öre.
        foreach ([...array_filter($debts, fn (PersonalDebt $debt): bool => $debt->isMoved()), ...array_filter($debts, fn (PersonalDebt $debt): bool => ! $debt->isMoved())] as $debt) {
            if ($forecasts->isUnknownIn($debt, $forecasts->now->startOfMonth())) {
                return null;
            }

            foreach ($histories[$debt->id]->months() as $month) {
                $key = $month->month->format('Y-m');
                $counted = self::counted($month, $debt->currency, $movedInto[$debt->id][$key] ?? null, $rates, $currency);

                if (! $counted instanceof HistoryMonth) {
                    return null;
                }

                $rows[$key][$debt->id] = $counted;

                if ($debt->moved_to_id !== null) {
                    $movedInto[$debt->moved_to_id][$key] = ($movedInto[$debt->moved_to_id][$key] ?? 0) - $counted->movedMinor;
                }
            }
        }

        ksort($rows);
        $months = [];

        foreach (array_slice($rows, -DebtHistory::MAX_MONTHS) as $key => $ofMonth) {
            $listed = [];

            foreach ($debts as $debt) {
                if (isset($ofMonth[$debt->id])) {
                    $listed[] = [$debt, $ofMonth[$debt->id]];
                }
            }

            $months[] = ['total' => self::total(CarbonImmutable::parse($key.'-01'), array_column($listed, 1)), 'debts' => $listed];
        }

        return $months;
    }

    /**
     * A month in another currency. Each amount is converted by itself, so what is owed after a month is what is owed before the
     * next, and interest and fees take what the rounding leaves: by itself a rounded amount may make them an öre or two more or
     * less, and even below 0.
     *
     * @param  int|null  $movedMinor  what came with debts that moved in, in the other currency; null when none did
     */
    private static function counted(#[SensitiveParameter] HistoryMonth $month, #[SensitiveParameter] string $from, #[SensitiveParameter] ?int $movedMinor, PersonalRates $rates, string $currency): ?HistoryMonth
    {
        if ($from === $currency) {
            return $month;
        }

        $counted = [];

        foreach ([$month->beforeMinor, $month->startedMinor, $month->movedMinor, $month->newMinor, $month->correctionMinor, $month->paidMinor, $month->overpaidMinor, $month->afterMinor, $month->plannedMinor] as $minor) {
            $amount = $rates->count(Money::of($minor, $from), $currency, CarbonImmutable::today());

            if (! $amount instanceof Money) {
                return null;
            }

            $counted[] = $amount->minor;
        }

        [$before, $started, $moved, $new, $correction, $paid, $overpaid, $after, $planned] = $counted;
        $moved = $movedMinor ?? $moved;

        return new HistoryMonth(
            month: $month->month,
            beforeMinor: $before,
            startedMinor: $started,
            movedMinor: $moved,
            newMinor: $new,
            correctionMinor: $correction,
            costsMinor: $after - $before - $started - $moved - $new - $correction + $paid,
            paidMinor: $paid,
            overpaidMinor: $overpaid,
            afterMinor: $after,
            plannedMinor: $planned,
            byPlan: $month->byPlan,
            isExpected: $month->isExpected,
        );
    }

    /**
     * @param  list<HistoryMonth>  $months  one of each debt, all in the same currency
     */
    private static function total(CarbonImmutable $month, #[SensitiveParameter] array $months): HistoryMonth
    {
        return new HistoryMonth(
            month: $month,
            beforeMinor: array_sum(array_column($months, 'beforeMinor')),
            startedMinor: array_sum(array_column($months, 'startedMinor')),
            movedMinor: array_sum(array_column($months, 'movedMinor')),
            newMinor: array_sum(array_column($months, 'newMinor')),
            correctionMinor: array_sum(array_column($months, 'correctionMinor')),
            costsMinor: array_sum(array_column($months, 'costsMinor')),
            paidMinor: array_sum(array_column($months, 'paidMinor')),
            overpaidMinor: array_sum(array_column($months, 'overpaidMinor')),
            afterMinor: array_sum(array_column($months, 'afterMinor')),
            plannedMinor: array_sum(array_column($months, 'plannedMinor')),
            byPlan: array_any($months, fn (HistoryMonth $month): bool => $month->byPlan),
            isExpected: array_any($months, fn (HistoryMonth $month): bool => $month->isExpected),
        );
    }

    /**
     * @param  array<string, DebtHistory>  $histories  by debt id
     */
    private static function sumAbovePlan(DebtForecasts $forecasts, #[SensitiveParameter] array $histories, PersonalRates $rates, string $currency): ?int
    {
        $sum = 0;

        foreach ($forecasts->debts() as $debt) {
            $counted = $rates->count(Money::of($histories[$debt->id]->abovePlan(), $debt->currency), $currency, CarbonImmutable::today());

            if (! $counted instanceof Money) {
                return null;
            }

            $sum += $counted->minor;
        }

        return $sum;
    }

    /**
     * @param  array<string, DebtHistory>  $histories  by debt id
     * @return list<CarbonImmutable>
     */
    private static function allBelowPlan(#[SensitiveParameter] array $histories): array
    {
        $below = [];

        foreach ($histories as $history) {
            foreach ($history->belowPlan() as $month) {
                $below[$month->format('Y-m')] = $month;
            }
        }

        ksort($below);

        return array_values($below);
    }
}
