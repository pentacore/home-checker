<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Money\Money;
use App\Personal\PersonalRates;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * The line of what all debts of one person come to, or one of them alone: with the older balances before they were followed,
 * and the forecast after the present month.
 *
 * Something that is not new was owed before its first figure too, so until then it is missing, and it joins there. That is a
 * debt, or a loan that is added to a collected one after its first month: the older balances of the debt are not about it. A
 * loan that came with a move is the old debt before it.
 */
final readonly class HistoryLine
{
    /**
     * @param  list<HistoryPoint>  $points  one a month, the earliest first
     * @param  list<array{month: CarbonImmutable, name: string}>  $joins  the earliest first
     */
    private function __construct(
        #[SensitiveParameter] public array $points,
        #[SensitiveParameter] public array $joins,
    ) {}

    /**
     * The line ends before the first month in which a debt has outgrown what can be counted.
     *
     * @param  array<string, DebtHistory>  $histories  of every debt, by its id
     * @return self|null null when an amount cannot be counted in the currency
     */
    public static function of(DebtForecasts $forecasts, #[SensitiveParameter] array $histories, PersonalRates $rates, string $currency, CarbonImmutable $today): ?self
    {
        [$months, $entries] = self::months($forecasts, $forecasts->debts(), $histories);
        $points = [];

        foreach ($months as $month) {
            $sum = $rates->sum($month['owed'], $currency, $today);

            if (! $sum instanceof Money) {
                return null;
            }

            $points[] = new HistoryPoint($month['month'], $sum->minor, $month['kind'], $month['missing']);
        }

        return new self($points, self::joins($points, $entries));
    }

    /**
     * The line of one debt alone, in its own currency.
     */
    public static function ofDebt(DebtForecasts $forecasts, PersonalDebt $debt, #[SensitiveParameter] DebtHistory $history): self
    {
        [$months, $entries] = self::months($forecasts, [$debt], [$debt->id => $history]);
        $points = array_map(fn (array $month): HistoryPoint => new HistoryPoint($month['month'], array_sum(array_column($month['owed'], 'minor')), $month['kind'], $month['missing']), $months);

        return new self($points, self::joins($points, $entries));
    }

    /**
     * The line of one loan of a collected debt alone. The older balances are not about it by itself, so it starts with the loan,
     * and nothing is missing from it.
     */
    public static function ofLoan(DebtForecasts $forecasts, PersonalDebt $debt, DebtLoan $loan, #[SensitiveParameter] DebtHistory $history): self
    {
        $present = $forecasts->now->startOfMonth();
        $earliest = $present->subMonths(DebtHistory::MAX_MONTHS - 1);
        $points = [];

        foreach (self::known($forecasts, $debt, $loan->startsFrom(), $history) as $key => $minor) {
            $month = CarbonImmutable::parse($key.'-01');

            if ($month >= $earliest) {
                $points[] = new HistoryPoint($month, $minor, $month > $present ? HistoryPointKind::Coming : HistoryPointKind::Known, []);
            }
        }

        return new self($points, []);
    }

    /**
     * What each debt that has a figure owes after each month, with what is missing, and what joins when.
     *
     * @param  list<PersonalDebt>  $debts
     * @param  array<string, DebtHistory>  $histories  of each of them, by its id
     * @return array{list<array{month: CarbonImmutable, owed: list<Money>, kind: HistoryPointKind, missing: list<string>}>, list<array{name: string, from: string}>}
     */
    private static function months(DebtForecasts $forecasts, #[SensitiveParameter] array $debts, #[SensitiveParameter] array $histories): array
    {
        $present = $forecasts->now->startOfMonth();
        $owed = [];
        $entries = [];
        $starts = [];

        foreach ($debts as $debt) {
            $older = $histories[$debt->id]->older();
            $starts[$debt->id] = array_key_first($older) ?? $debt->firstMonth()->format('Y-m');
            $owed[$debt->id] = [self::known($forecasts, $debt, $debt->firstMonth(), $histories[$debt->id]), self::between($debt, $older)];
            $entries = [...$entries, ...self::entries($debt, $starts[$debt->id])];
        }

        if ($starts === []) {
            return [[], []];
        }

        // As far back as the table goes at most.
        $first = max(CarbonImmutable::parse(min($starts).'-01'), $present->subMonths(DebtHistory::MAX_MONTHS - 1));
        $last = $present->addMonths(DebtHistory::MONTHS_TO_COME);
        $months = [];

        for ($month = $first; $month <= $last; $month = $month->addMonth()) {
            $key = $month->format('Y-m');
            $amounts = [];
            $isBetween = false;

            foreach ($debts as $debt) {
                if ($key < $starts[$debt->id]) {
                    continue;
                }

                [$known, $between] = $owed[$debt->id];
                $minor = $known[$key] ?? $between[$key] ?? null;

                if ($minor === null) {
                    break 2;
                }

                $amounts[] = Money::of($minor, $debt->currency);
                $isBetween = $isBetween || ! isset($known[$key]);
            }

            $missing = array_column(array_filter($entries, fn (array $entry): bool => $entry['from'] > $key), 'name');
            $months[] = ['month' => $month, 'owed' => $amounts, 'missing' => $missing, 'kind' => match (true) {
                $month > $present => HistoryPointKind::Coming,
                $missing !== [] => HistoryPointKind::Partial,
                $isBetween => HistoryPointKind::Between,
                default => HistoryPointKind::Known,
            }];
        }

        return [$months, $entries];
    }

    /**
     * What is owed after each month in which that is known: the older balances, and all months from the first one followed on.
     *
     * @return array<string, int> by month (`Y-m`)
     */
    private static function known(DebtForecasts $forecasts, PersonalDebt $debt, CarbonImmutable $first, #[SensitiveParameter] DebtHistory $history): array
    {
        $known = $history->older();
        $after = [];

        foreach ($history->months() as $month) {
            $after[$month->month->format('Y-m')] = $month->afterMinor;
        }

        $unknown = $forecasts->unknownFrom($debt);

        for ($month = $first; $month <= $forecasts->now && (! $unknown instanceof CarbonImmutable || $month < $unknown); $month = $month->addMonth()) {
            // Nothing was owed in a month the history leaves out: a card that ended and still owes has every one.
            $known[$month->format('Y-m')] = $after[$month->format('Y-m')] ?? 0;
        }

        return [...$known, ...$history->coming()];
    }

    /**
     * The straight line between the older balances, and from the last of them to the first balance of the debt: both are what
     * was owed in a month before it was paid. Of a collected debt that is the first balances of the loans they are the sum of.
     *
     * @param  array<string, int>  $older  by month (`Y-m`), the earliest first
     * @return array<string, int> by month (`Y-m`), only those in between
     */
    private static function between(PersonalDebt $debt, #[SensitiveParameter] array $older): array
    {
        if ($older === []) {
            return [];
        }

        $first = $debt->kind === DebtKind::Collected
            ? $debt->loansWithOlder()->sum(fn (DebtLoan $loan): int => $loan->balances->firstOrFail()->balance_minor)
            : $debt->balances->firstOrFail()->balance_minor;
        $stops = DebtMath::byIndex([...$older, $debt->firstMonth()->format('Y-m') => $first]);
        $between = [];
        $from = null;
        $before = 0;

        foreach ($stops as $to => $minor) {
            $from ??= $to;
            $length = $to - $from;

            for ($step = 1; $step < $length; $step++) {
                // Rounded half up: nothing here is below 0.
                $between[DebtMath::month($from + $step)->format('Y-m')] = intdiv(2 * ($before * ($length - $step) + $minor * $step) + $length, 2 * $length);
            }

            $from = $to;
            $before = $minor;
        }

        return $between;
    }

    /**
     * What was owed before it has a figure, with the month it gets one.
     *
     * @param  string  $start  the month (`Y-m`) of the first figure of the debt
     * @return list<array{name: string, from: string}>
     */
    private static function entries(PersonalDebt $debt, #[SensitiveParameter] string $start): array
    {
        if ($debt->kind !== DebtKind::Collected) {
            return $debt->is_new ? [] : [['name' => $debt->name, 'from' => $start]];
        }

        $entries = $debt->loansWithOlder()->isEmpty() ? [] : [['name' => $debt->name, 'from' => $start]];
        $later = $debt->loans->diff($debt->firstLoans())->reject(fn (DebtLoan $loan): bool => $loan->came_with_move || $loan->is_new);

        foreach ($later as $loan) {
            $entries[] = ['name' => $loan->name, 'from' => $loan->startsFrom()->format('Y-m')];
        }

        return $entries;
    }

    /**
     * @param  list<HistoryPoint>  $points
     * @param  list<array{name: string, from: string}>  $entries
     * @return list<array{month: CarbonImmutable, name: string}>
     */
    private static function joins(#[SensitiveParameter] array $points, #[SensitiveParameter] array $entries): array
    {
        $joins = [];

        // What is there from the first point on does not join.
        foreach (array_slice($points, 1) as $point) {
            foreach ($entries as $entry) {
                if ($entry['from'] === $point->month->format('Y-m')) {
                    $joins[] = ['month' => $point->month, 'name' => $entry['name']];
                }
            }
        }

        return $joins;
    }
}
