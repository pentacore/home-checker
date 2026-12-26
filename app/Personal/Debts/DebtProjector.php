<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Costs\LineConverter;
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

        $plans = DebtMath::byMonth($terms->plans);
        $current = array_find(array_reverse($plans), fn (DebtPlan $plan): bool => $plan->from <= $next->month) ?? $plans[0] ?? null;

        if ($current === null || array_any($plans, fn (DebtPlan $plan): bool => $plan->from >= $current->from && $plan->purchasesMinor > 0)) {
            return null;
        }

        $interval = $current->interval->months() ?? 1;
        $late = max(0, DebtMath::index($next->month) - DebtMath::index($current->dueFrom));
        $dueFrom = $current->dueFrom->addMonths(intdiv($late + $interval - 1, $interval) * $interval);

        return DebtMath::lowestAmount($next->owedMinor, $terms->currency, fn (int $minor): bool => self::run(
            $terms->withPlan(new DebtPlan($next->month, PaymentWay::Same, $minor, null, $current->interval, $dueFrom, 0), dropLater: true),
            $now,
            untilDecided: true,
        )->outcome === DebtOutcome::PaidOff);
    }

    /**
     * With `$untilDecided` the run also ends when a payment leaves no less than the one before it and nothing changes any
     * more: more owed never leaves less after the same payment, so the debt never falls again. Only the outcome is worked
     * out then, without the rows, as the search for a payment runs many times.
     */
    private static function run(#[SensitiveParameter] DebtTerms $terms, CarbonImmutable $now, bool $untilDecided): DebtForecast
    {
        $isCard = $terms->kind->isCard();
        $balances = DebtMath::byIndex($terms->balances);
        throw_if($balances === [], InvalidArgumentException::class, 'A debt needs a balance.');

        $paid = DebtMath::byIndex($terms->paid);
        $first = min(array_keys($balances));
        $rates = DebtMath::startingAt($terms->rates, $first);
        $plans = DebtMath::startingAt($terms->plans, $first);
        $rate = $rates[$first] ?? throw new InvalidArgumentException('A debt needs a rate from its first month.');
        $plan = $plans[$first] ?? throw new InvalidArgumentException('A debt needs a plan from its first month.');
        self::assertPercents($rates, $plans);

        $lastBalance = max(array_keys($balances));
        $lastChange = $untilDecided ? self::lastChange($rates, $plans, $balances, $paid) : null;
        $ended = $terms->endedFrom instanceof CarbonImmutable ? DebtMath::index($terms->endedFrom) : null;
        $moved = $terms->movedFrom instanceof CarbonImmutable ? DebtMath::index($terms->movedFrom) : null;
        $end = DebtMath::index($now) + self::MAX_MONTHS;
        $stop = min($end, $ended ?? $end, $moved ?? $end);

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

        for ($index = $first; $index < $stop; $index++) {
            $rate = $rates[$index] ?? $rate;
            $plan = $plans[$index] ?? $plan;
            $entered = $balances[$index] ?? null;
            $owed = $entered ?? $owed;

            if ($owed > LineConverter::MAX_BASE_MINOR) {
                $outgrown = true;

                break;
            }

            $late = $index - DebtMath::index($plan->dueFrom);
            $isDue = $late >= 0 && $late % ($plan->interval->months() ?? 1) === 0;

            if ($isCard) {
                $row = self::cardMonth($month, $plan, $rate, $owed, $isDue, $paid[$index] ?? null);
                $after = $row->leftMinor + $row->interestMinor + $row->feeMinor + $plan->purchasesMinor;
            } else {
                $waiting[] = $rate->percent;
                $unpaid = $entered === null
                    ? $unpaid + DebtMath::part($owed, $rate->percent, DebtMath::MONTHLY)
                    : array_sum(array_map(fn (string $percent): int => DebtMath::part($owed, $percent, DebtMath::MONTHLY), $waiting));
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
        $outcome = $moved !== null && $index >= $moved
            ? DebtOutcome::Moved
            : self::outcome($owed, $before, $unpaid, $isCard && ! $hasEnded && $plan->purchasesMinor > 0, $outgrown);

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
            $left > 0 ? DebtMath::part($left, $rate->percent, DebtMath::MONTHLY) : 0,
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
     * Where the run ended, unless the debt moved.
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
            PaymentWay::Lowest => min(max(DebtMath::part($owed, $plan->percent ?? '', DebtMath::WHOLE), $plan->amountMinor), $owed + $costs),
            PaymentWay::Minimum => throw new InvalidArgumentException('Only collected loans are paid by their minimums.'),
        };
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
            DebtMath::decimal($rate->percent);
        }

        foreach ($plans as $plan) {
            if ($plan->way === PaymentWay::Lowest || $plan->percent !== null) {
                DebtMath::decimal($plan->percent ?? '');
            }
        }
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
            ...array_values(array_map(fn (DebtPlan $plan): int => DebtMath::index($plan->dueFrom), $plans)),
        ]);
    }
}
