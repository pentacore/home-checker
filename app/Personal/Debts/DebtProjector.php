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
        $rate = $rates[$first] ?? throw new InvalidArgumentException('A debt needs a rate from its first month.');
        $plan = $plans[$first] ?? throw new InvalidArgumentException('A debt needs a plan from its first month.');
        self::assertPercents($rates, $plans);

        $lastBalance = max(array_keys($balances));
        $lastChange = $untilDecided ? self::lastChange($rates, $plans, $balances, $paid) : null;
        $ended = $terms->endedFrom instanceof CarbonImmutable ? self::index($terms->endedFrom) : null;
        $end = self::index($now) + self::MAX_MONTHS;

        $month = CarbonImmutable::parse(sprintf('%04d-%02d-01', intdiv($first - 1, 12), ($first - 1) % 12 + 1));
        $rows = [];
        $intervals = [];
        $before = 0;
        $owed = 0;
        // A card that ended before its first bill still owes what was entered.
        $left = $balances[$lastBalance];
        /** @var list<string> $waiting the rates of the months whose interest is not yet paid */
        $waiting = [];
        $unpaid = 0;
        $leftBefore = null;
        $outgrown = false;

        for ($index = $first; $index < $end && ($ended === null || $index < $ended); $index++) {
            $rate = $rates[$index] ?? $rate;
            $plan = $plans[$index] ?? $plan;
            $entered = $balances[$index] ?? null;
            $owed = $entered ?? $owed;

            if ($owed > LineConverter::MAX_BASE_MINOR) {
                $outgrown = true;

                break;
            }

            $late = $index - self::index($plan->dueFrom);
            $isDue = $late >= 0 && $late % ($plan->interval->months() ?? 1) === 0;

            if ($isCard) {
                $row = self::cardMonth($month, $plan, $rate, $owed, $isDue, $paid[$index] ?? null);
                $after = $row->leftMinor + $row->interestMinor + $row->feeMinor + $plan->purchasesMinor;
            } else {
                $waiting[] = $rate->percent;
                $unpaid = $entered === null
                    ? $unpaid + self::part($owed, $rate->percent, self::MONTHLY)
                    : array_sum(array_map(fn (string $percent): int => self::part($owed, $percent, self::MONTHLY), $waiting));
                $row = self::loanMonth($month, $plan, $rate, $owed, $unpaid, $isDue, $paid[$index] ?? null);
                $after = $row->leftMinor;

                if ($isDue) {
                    $unpaid = 0;
                    $waiting = [];
                }
            }

            if (! $untilDecided) {
                if ($row->due) {
                    $intervals[count($rows)] = $plan->interval;
                }

                $rows[] = $row;
                $month = $month->addMonth();
            }

            $left = $row->leftMinor;
            $before = $owed;
            $owed = $after;

            if (! $isCard && $owed === 0 && $unpaid === 0 && $index >= $lastBalance) {
                break;
            }

            if ($row->due && $lastChange !== null && $index > $lastChange) {
                if ($leftBefore !== null && $owed >= $leftBefore) {
                    break;
                }

                $leftBefore = $owed;
            }
        }

        // An ended card gets no more bills.
        $hasEnded = $ended !== null && $index >= $ended;
        $owed = $hasEnded ? $left : $owed;
        $outcome = self::outcome($owed, $before, $unpaid, $isCard && ! $hasEnded && $plan->purchasesMinor > 0, $outgrown);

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
     * A month of a card: the payment first, then the interest on what is left and the fee, both for the next bill.
     *
     * @param  int|null  $paid  null when the month goes by the plan
     */
    private static function cardMonth(CarbonImmutable $month, #[SensitiveParameter] DebtPlan $plan, #[SensitiveParameter] DebtRate $rate, #[SensitiveParameter] int $owed, bool $due, #[SensitiveParameter] ?int $paid): DebtMonth
    {
        $planned = $due ? self::planned($plan, $owed, 0) : 0;
        $pays = min($paid ?? $planned, $owed);
        $left = $owed - $pays;

        return new DebtMonth(
            $month,
            $owed,
            $left > 0 ? self::part($left, $rate->percent, self::MONTHLY) : 0,
            $left > 0 ? $rate->feeMinor : 0,
            $due,
            $planned,
            $pays,
            $left,
        );
    }

    /**
     * A month of a debt that is not a card. When it is due the payment covers the fee, then the interest, then the debt.
     *
     * @param  int  $unpaid  the interest since the last due month, this month's included
     * @param  int|null  $paid  null when the month goes by the plan
     */
    private static function loanMonth(CarbonImmutable $month, #[SensitiveParameter] DebtPlan $plan, #[SensitiveParameter] DebtRate $rate, #[SensitiveParameter] int $owed, #[SensitiveParameter] int $unpaid, bool $due, #[SensitiveParameter] ?int $paid): DebtMonth
    {
        // Nothing falls due while nothing is owed.
        $due = $due && ($owed > 0 || $unpaid > 0);
        $interest = $due ? $unpaid : 0;
        $fee = $due ? $rate->feeMinor : 0;
        $planned = $due ? self::planned($plan, $owed, $interest + $fee) : 0;
        $pays = min($paid ?? $planned, $owed + $interest + $fee);

        return new DebtMonth($month, $owed, $interest, $fee, $due, $planned, $pays, $owed + $interest + $fee - $pays);
    }

    /**
     * Where the run ended.
     *
     * @param  int  $before  what was owed a month earlier
     * @param  int  $unpaid  the interest not yet paid
     * @param  bool  $inUse  whether it is a card that gets new purchases, which never stays at zero
     */
    private static function outcome(#[SensitiveParameter] int $owed, #[SensitiveParameter] int $before, #[SensitiveParameter] int $unpaid, bool $inUse, bool $outgrown): DebtOutcome
    {
        return match (true) {
            $owed === 0 && $unpaid === 0 => DebtOutcome::PaidOff,
            ! $inUse => DebtOutcome::Never,
            $outgrown, $owed > $before => DebtOutcome::Grows,
            default => DebtOutcome::Settles,
        };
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
            PaymentWay::Lowest => min(max(self::part($owed, $plan->percent ?? '', self::WHOLE), $plan->amountMinor), $owed + $costs),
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
        $tenThousandths = bcmul(self::decimal($percent), '10000', 0);
        $twice = bcmul(bcmul((string) $minor, $tenThousandths, 0), '2', 0);

        // Twice the fraction plus one half, over twice the divisor: bcdiv truncates, which is then the rounding.
        return (int) bcdiv(bcadd($twice, bcdiv($twiceDivisor, '2', 0), 0), $twiceDivisor, 0);
    }

    /**
     * Every percent is checked, whether or not the run gets to it.
     *
     * @param  array<int, DebtRate>  $rates
     * @param  array<int, DebtPlan>  $plans
     */
    private static function assertPercents(#[SensitiveParameter] array $rates, #[SensitiveParameter] array $plans): void
    {
        foreach ($rates as $rate) {
            self::decimal($rate->percent);
        }

        foreach ($plans as $plan) {
            if ($plan->way === PaymentWay::Lowest || $plan->percent !== null) {
                self::decimal($plan->percent ?? '');
            }
        }
    }

    /**
     * @return numeric-string
     */
    private static function decimal(#[SensitiveParameter] string $percent): string
    {
        throw_if(preg_match('/^\d+(\.\d{1,4})?$/D', $percent) !== 1 || ! is_numeric($percent), InvalidArgumentException::class, 'A percent is a decimal number with at most four decimals.');

        return $percent;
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
