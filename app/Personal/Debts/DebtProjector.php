<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Costs\LineConverter;
use App\Money\Currencies;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Projects a debt month by month from its first balance. A pure calculation in whole minor units; each interest amount is
 * rounded half up once a month.
 *
 * A debt that is not a card gets a month's interest on what is owed at the start of the month. It waits, without interest of
 * its own, for the next due month, whose payment covers the fee, then the interest, then the debt; what it does not cover
 * is added to the debt. A payment in a month that is not due goes to the debt in full.
 *
 * A card's bill already holds its interest: the payment comes first, and a month's interest on what is left, the fee and the
 * expected purchases make the next bill.
 */
final class DebtProjector
{
    /** The longest a debt is projected from the present month: 100 years. */
    public const int MAX_MONTHS = 1200;

    /** 2 x 12 x 100 x 10 000: twice what a yearly percent of four decimals is divided by for a month. */
    private const string MONTHLY = '24000000';

    /** 2 x 100 x 10 000: twice what a percent of four decimals is divided by. */
    private const string WHOLE = '2000000';

    public static function project(#[SensitiveParameter] DebtTerms $terms, CarbonImmutable $now): DebtForecast
    {
        return self::run($terms, $now, untilDecided: false);
    }

    /**
     * The lowest payment in whole units of the currency that pays the debt off, paid the `Same` way from the first month
     * without a payment, in the months already due. Null for a card with purchases, and when nothing is left to pay.
     */
    public static function lowestPayment(#[SensitiveParameter] DebtTerms $terms, CarbonImmutable $now): ?int
    {
        $forecast = self::project($terms, $now);
        $next = $forecast->nextUnpaid();

        if (! $next instanceof DebtMonth || $forecast->payoffMonth()?->lessThan($next->month) === true || ($next->owedMinor === 0 && $forecast->payments() === 0)) {
            return null;
        }

        $plans = self::byMonth($terms->plans);
        $current = array_find(array_reverse($plans), fn (DebtPlan $plan): bool => $plan->from <= $next->month) ?? $plans[0] ?? null;

        if ($current === null || array_any($plans, fn (DebtPlan $plan): bool => $plan->from >= $current->from && $plan->purchasesMinor > 0)) {
            return null;
        }

        $interval = $current->interval->months() ?? 1;
        $late = max(0, self::index($next->month) - self::index($current->dueFrom));
        $dueFrom = $current->dueFrom->addMonths(intdiv($late + $interval - 1, $interval) * $interval);
        $unit = 10 ** Currencies::fractionDigits($terms->currency);

        $paysOff = fn (int $units): bool => self::run(
            $terms->withPlan(new DebtPlan($next->month, PaymentWay::Same, $units * $unit, null, $current->interval, $dueFrom, 0), dropLater: true),
            $now,
            untilDecided: true,
        )->outcome === DebtOutcome::PaidOff;

        // What is owed is mostly enough at once; interest and fee may ask for more.
        $low = 0;
        $high = max(1, intdiv($next->owedMinor, $unit));

        while (! $paysOff($high)) {
            if ($high * $unit > 4 * LineConverter::MAX_BASE_MINOR) {
                return null;
            }

            $low = $high;
            $high *= 2;
        }

        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);

            if ($paysOff($middle)) {
                $high = $middle;
            } else {
                $low = $middle;
            }
        }

        return $high * $unit;
    }

    /**
     * With `$untilDecided` the run also ends when a payment leaves no less than the one before it and nothing changes any
     * more: more owed never leaves less after the same payment, so the debt never falls again. Only the outcome is worked
     * out then, without the rows, as the search for a payment runs many times.
     */
    private static function run(#[SensitiveParameter] DebtTerms $terms, CarbonImmutable $now, bool $untilDecided): DebtForecast
    {
        $isCard = $terms->kind->isCard();
        $balances = self::byIndex($terms->balances);
        throw_if($balances === [], InvalidArgumentException::class, 'A debt needs a balance.');

        $paid = self::byIndex($terms->paid);
        $first = min(array_keys($balances));
        $rates = self::startingAt($terms->rates, $first);
        $plans = self::startingAt($terms->plans, $first);
        $lastBalance = max(array_keys($balances));
        $lastChange = $untilDecided ? self::lastChange($rates, $plans, $balances, $paid) : null;
        $ended = $terms->endedFrom instanceof CarbonImmutable ? self::index($terms->endedFrom) : null;
        $end = self::index($now) + self::MAX_MONTHS;

        $month = CarbonImmutable::parse(sprintf('%04d-%02d-01', intdiv($first - 1, 12), ($first - 1) % 12 + 1));
        $dueFrom = 0;
        $before = 0;
        $left = 0;
        $rows = [];
        $intervals = [];
        $owed = 0;
        /** @var list<string> $waiting the rates of the months whose interest is not yet paid */
        $waiting = [];
        $interestSoFar = 0;
        $leftBefore = null;
        $outgrown = false;
        $rate = null;
        $plan = null;

        for ($index = $first; $index < $end && ($ended === null || $index < $ended); $index++) {
            $rate = $rates[$index] ?? $rate;

            if (isset($plans[$index])) {
                $plan = $plans[$index];
                $dueFrom = self::index($plan->dueFrom);
            }

            $percent = $rate->percent ?? '0';
            $entered = $balances[$index] ?? null;
            $owed = $entered ?? $owed;

            if ($owed > LineConverter::MAX_BASE_MINOR) {
                $outgrown = true;

                break;
            }

            $due = $plan instanceof DebtPlan && $index >= $dueFrom && ($index - $dueFrom) % ($plan->interval->months() ?? 1) === 0;
            $interest = 0;
            $fee = 0;

            if ($isCard) {
                $planned = $due ? self::planned($plan, $owed, 0) : 0;
                $pays = min($paid[$index] ?? $planned, $owed);
                $left = $owed - $pays;

                if ($left > 0) {
                    $interest = self::part($left, $percent, self::MONTHLY);
                    $fee = $rate->feeMinor ?? 0;
                }

                $after = $left + $interest + $fee + ($plan->purchasesMinor ?? 0);
            } else {
                $waiting[] = $percent;
                $interestSoFar = $entered === null
                    ? $interestSoFar + self::part($owed, $percent, self::MONTHLY)
                    : array_sum(array_map(fn (string $percent): int => self::part($owed, $percent, self::MONTHLY), $waiting));

                $settled = $owed === 0 && $interestSoFar === 0;

                if ($due) {
                    $interest = $interestSoFar;
                    $fee = $settled ? 0 : $rate->feeMinor ?? 0;
                    $interestSoFar = 0;
                    $waiting = [];
                }

                // Nothing falls due while nothing is owed.
                $due = $due && ! $settled;
                $planned = $due ? self::planned($plan, $owed, $interest + $fee) : 0;
                $pays = min($paid[$index] ?? $planned, $owed + $interest + $fee);
                $left = $owed + $interest + $fee - $pays;
                $after = $left;
            }

            if (! $untilDecided) {
                if ($due) {
                    $intervals[count($rows)] = $plan->interval;
                }

                $rows[] = new DebtMonth($month, $owed, $interest, $fee, $due, $planned, $pays, $left);
                $month = $month->addMonth();
            }

            $before = $owed;
            $owed = $after;

            if (! $isCard && $owed === 0 && $interestSoFar === 0 && $index >= $lastBalance) {
                break;
            }

            if ($due && $lastChange !== null && $index > $lastChange) {
                if ($leftBefore !== null && $owed >= $leftBefore) {
                    break;
                }

                $leftBefore = $owed;
            }
        }

        // An ended card gets no more bills.
        if ($ended !== null && $index >= $ended) {
            $owed = $left;
            $plan = null;
        }

        $outcome = match (true) {
            $owed === 0 && $interestSoFar === 0 => DebtOutcome::PaidOff,
            ! $isCard, ($plan->purchasesMinor ?? 0) === 0 => DebtOutcome::Never,
            $outgrown, $owed > $before => DebtOutcome::Grows,
            default => DebtOutcome::Settles,
        };

        return new DebtForecast(
            $rows,
            $intervals,
            $outcome,
            $owed,
            $outcome === DebtOutcome::Settles && $owed === $before ? $owed : null,
            $terms->paid,
            $now,
        );
    }

    /**
     * What the plan pays in a due month, never more than all there is to pay.
     *
     * @param  int  $costs  the interest and the fee on top of what is owed; 0 for a card, whose bill holds them
     */
    private static function planned(#[SensitiveParameter] DebtPlan $plan, #[SensitiveParameter] int $owed, #[SensitiveParameter] int $costs): int
    {
        return match ($plan->way) {
            PaymentWay::Same => min($plan->amountMinor, $owed + $costs),
            PaymentWay::Straight => min($plan->amountMinor, $owed) + $costs,
            PaymentWay::Full => $owed + $costs,
            PaymentWay::Lowest => min(max(self::part($owed, $plan->percent ?? '0', self::WHOLE), $plan->amountMinor), $owed + $costs),
        };
    }

    /**
     * A percent of an amount, rounded half up to a whole minor unit. The percent counts as ten thousandths, so all is done in
     * integers.
     *
     * @param  numeric-string  $twiceDivisor  twice what the amount times the ten thousandths is divided by
     */
    private static function part(#[SensitiveParameter] int $minor, #[SensitiveParameter] string $percent, string $twiceDivisor): int
    {
        $tenThousandths = bcmul(is_numeric($percent) ? $percent : '0', '10000', 0);
        $twice = bcmul(bcmul((string) $minor, $tenThousandths, 0), '2', 0);

        // Twice the fraction plus one half, over twice the divisor: bcdiv truncates, which is then the rounding.
        return (int) bcdiv(bcadd($twice, bcdiv($twiceDivisor, '2', 0), 0), $twiceDivisor, 0);
    }

    /**
     * The last month in which anything is entered or starts.
     *
     * @param  array<int, DebtRate>  $rates
     * @param  array<int, DebtPlan>  $plans
     * @param  non-empty-array<int, int>  $balances
     * @param  array<int, int>  $paid
     */
    private static function lastChange(#[SensitiveParameter] array $rates, #[SensitiveParameter] array $plans, #[SensitiveParameter] array $balances, #[SensitiveParameter] array $paid): int
    {
        return max([
            ...array_keys($balances),
            ...array_keys($paid),
            ...array_keys($rates),
            ...array_keys($plans),
            ...array_values(array_map(fn (DebtPlan $plan): int => self::index($plan->dueFrom), $plans)),
        ]);
    }

    /**
     * @template T of DebtRate|DebtPlan
     *
     * @param  list<T>  $entries
     * @return list<T> the earliest first
     */
    private static function byMonth(#[SensitiveParameter] array $entries): array
    {
        usort($entries, fn (DebtRate|DebtPlan $a, DebtRate|DebtPlan $b): int => $a->from <=> $b->from);

        return $entries;
    }

    /**
     * @template T of DebtRate|DebtPlan
     *
     * @param  list<T>  $entries
     * @return array<int, T> by the number of the month each starts in; the one in force in the first month starts there
     */
    private static function startingAt(#[SensitiveParameter] array $entries, int $first): array
    {
        $starting = [];

        foreach (self::byMonth($entries) as $entry) {
            $starting[max($first, self::index($entry->from))] = $entry;
        }

        return $starting;
    }

    /**
     * @param  array<string, int>  $months  by month (`Y-m`)
     * @return array<int, int> by the month's number
     */
    private static function byIndex(#[SensitiveParameter] array $months): array
    {
        $byIndex = [];

        foreach ($months as $month => $minor) {
            [$year, $number] = explode('-', $month);
            $byIndex[(int) $year * 12 + (int) $number] = $minor;
        }

        return $byIndex;
    }

    /**
     * The month as a number that grows by one a month.
     */
    private static function index(CarbonImmutable $month): int
    {
        return $month->year * 12 + $month->month;
    }
}
