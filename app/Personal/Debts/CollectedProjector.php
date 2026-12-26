<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Costs\LineConverter;
use App\Personal\PaymentInterval;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Projects loans that are paid together month by month from the first balance. A pure calculation in whole minor units; each
 * loan's interest is rounded half up once a month.
 *
 * There is one payment, without a fee, every month in which something is owed. It covers the interest of every loan, then the
 * rest of each loan's minimum, and what is left goes to the loans in full; each step takes the highest rate first, and at the
 * same rate the loan added first. Interest that is not covered is added to its loan.
 */
final class CollectedProjector
{
    public static function project(#[SensitiveParameter] CollectedTerms $terms, CarbonImmutable $now): CollectedForecast
    {
        return self::run($terms, $now, untilDecided: false);
    }

    /**
     * The lowest payment in whole units of the currency that pays all loans off, paid the `Same` way from the first month
     * without a payment. Null when nothing is left to pay.
     */
    public static function lowestPayment(#[SensitiveParameter] CollectedTerms $terms, CarbonImmutable $now): ?int
    {
        $whole = self::project($terms, $now)->whole;
        $next = $whole->nextUnpaid();

        if (! $next instanceof DebtMonth || $whole->payoffMonth()?->lessThan($next->month) === true || ($next->owedMinor === 0 && $whole->payments() === 0)) {
            return null;
        }

        return DebtMath::lowestAmount($next->owedMinor, $terms->currency, fn (int $minor): bool => self::run(
            $terms->withPlan(new DebtPlan($next->month, PaymentWay::Same, $minor, null, PaymentInterval::Month, $next->month, 0), dropLater: true),
            $now,
            untilDecided: true,
        )->whole->outcome === DebtOutcome::PaidOff);
    }

    /**
     * With `$untilDecided` the run also ends when a payment leaves no less than was owed and nothing changes any more: then no
     * loan falls, and none ever will. Only the outcome is worked out then, without the months, as the search for a payment
     * runs many times.
     */
    private static function run(#[SensitiveParameter] CollectedTerms $terms, CarbonImmutable $now, bool $untilDecided): CollectedForecast
    {
        [$balances, $rates] = self::entered($terms->loans);
        $paid = DebtMath::byIndex($terms->paid);
        $balanceMonths = array_merge(...array_map(array_keys(...), $balances));
        throw_if($balanceMonths === [], InvalidArgumentException::class, 'Collected loans need a loan.');

        $first = min($balanceMonths);
        $lastBalance = max($balanceMonths);
        $plans = DebtMath::startingAt($terms->plans, $first);
        $plan = $plans[$first] ?? throw new InvalidArgumentException('Collected loans need a plan from their first month.');
        $lastChange = max($lastBalance, ...array_keys($paid), ...array_keys($plans), ...array_merge(...array_map(array_keys(...), $rates)));
        $end = DebtMath::index($now) + DebtProjector::MAX_MONTHS;

        $month = CarbonImmutable::parse(sprintf('%04d-%02d-01', intdiv($first - 1, 12), ($first - 1) % 12 + 1));
        $rows = [];
        $intervals = [];
        $months = [];
        $cleared = [];
        // By the loan's place among the loans, as the balances and rates. A loan owes nothing before it starts.
        $owed = array_map(fn (): int => 0, $terms->loans);
        $inForce = [];

        for ($index = $first; $index < $end; $index++) {
            $plan = $plans[$index] ?? $plan;

            foreach (array_keys($terms->loans) as $place) {
                $owed[$place] = $balances[$place][$index] ?? $owed[$place];

                if (isset($rates[$place][$index])) {
                    $inForce[$place] = $rates[$place][$index];
                }
            }

            $all = array_sum($owed);

            if ($all > LineConverter::MAX_BASE_MINOR) {
                break;
            }

            $before = $owed;
            [$planned, $interest, $shares] = self::month($plan, self::owingByRate($inForce, $owed), $owed, $paid[$index] ?? null);

            foreach ($shares as $place => $share) {
                $owed[$place] += $interest[$place] - $share;
            }

            $left = array_sum($owed);

            if (! $untilDecided) {
                // Nothing falls due while nothing is owed.
                if ($all > 0) {
                    $intervals[count($rows)] = PaymentInterval::Month;
                }

                $rows[] = new DebtMonth($month, $all, array_sum($interest), 0, $all > 0, $planned, array_sum($shares), $left);

                foreach ($terms->loans as $place => $loan) {
                    if (isset($shares[$place])) {
                        $months[$loan->id][$month->format('Y-m')] = new LoanMonth($month, $before[$place], $interest[$place], $shares[$place], $owed[$place]);
                        unset($cleared[$loan->id]);
                    }

                    // A balance of 0 for a loan already cleared does not clear it again.
                    if ($owed[$place] === 0 && (isset($shares[$place]) || isset($balances[$place][$index]))) {
                        $cleared[$loan->id] ??= $month;
                    }
                }

                $month = $month->addMonth();
            }

            if ($left === 0 && $index >= $lastBalance) {
                break;
            }

            if ($untilDecided && $index > $lastChange && $left >= $all) {
                break;
            }
        }

        $left = array_sum($owed);

        return new CollectedForecast(
            new DebtForecast(
                $rows,
                $intervals,
                $left === 0 ? DebtOutcome::PaidOff : DebtOutcome::Never,
                $left,
                null,
                $terms->paid,
                $now,
            ),
            $months,
            $cleared,
        );
    }

    /**
     * What is entered of each loan, by its place and the month's number. Every percent is checked, whether or not the run gets
     * to it.
     *
     * @param  list<LoanTerms>  $loans
     * @return array{list<non-empty-array<int, int>>, list<array<int, LoanRate>>} the balances and the rates
     */
    private static function entered(#[SensitiveParameter] array $loans): array
    {
        $balances = [];
        $rates = [];

        foreach ($loans as $loan) {
            $byIndex = DebtMath::byIndex($loan->balances);
            throw_if($byIndex === [], InvalidArgumentException::class, 'A loan needs a balance.');

            $first = min(array_keys($byIndex));
            $starting = DebtMath::startingAt($loan->rates, $first);
            throw_unless(isset($starting[$first]), InvalidArgumentException::class, 'A loan needs a rate from its first month.');

            foreach ($starting as $rate) {
                DebtMath::decimal($rate->percent);
            }

            $balances[] = $byIndex;
            $rates[] = $starting;
        }

        return [$balances, $rates];
    }

    /**
     * The loans that owe something, the highest rate first and at the same rate the one added first.
     *
     * @param  array<int, LoanRate>  $inForce  by the loan's place
     * @param  array<int, int>  $owed  by the loan's place
     * @return array<int, LoanRate> by the loan's place
     */
    private static function owingByRate(#[SensitiveParameter] array $inForce, #[SensitiveParameter] array $owed): array
    {
        $owing = array_filter($inForce, fn (int $place): bool => $owed[$place] > 0, ARRAY_FILTER_USE_KEY);
        // The rates are put in the order the loans start, which need not be the order they were added.
        ksort($owing);
        uasort($owing, fn (LoanRate $a, LoanRate $b): int => bccomp(DebtMath::decimal($b->percent), DebtMath::decimal($a->percent), 4));

        return $owing;
    }

    /**
     * What is planned in a month, and the interest and the share of the payment of each loan that owes something.
     *
     * @param  array<int, LoanRate>  $owing  by the loan's place, in the order they are paid
     * @param  array<int, int>  $owed  by the loan's place
     * @param  int|null  $paid  null when the month goes by the plan
     * @return array{int, array<int, int>, array<int, int>} the plan, the interest and the shares
     */
    private static function month(#[SensitiveParameter] DebtPlan $plan, #[SensitiveParameter] array $owing, #[SensitiveParameter] array $owed, #[SensitiveParameter] ?int $paid): array
    {
        $interest = [];
        $minimums = [];
        $payable = [];

        foreach ($owing as $place => $rate) {
            $interest[$place] = DebtMath::part($owed[$place], $rate->percent, DebtMath::MONTHLY);
            $payable[$place] = $owed[$place] + $interest[$place];
            $minimums[$place] = min($rate->minimumMinor, $payable[$place]);
        }

        $planned = match ($plan->way) {
            PaymentWay::Same => min($plan->amountMinor, array_sum($payable)),
            PaymentWay::Minimum => array_sum($minimums),
            default => throw new InvalidArgumentException('Collected loans are paid by the same amount or their minimums.'),
        };

        return [$planned, $interest, self::divide($paid ?? $planned, [$interest, $minimums, $payable])];
    }

    /**
     * Divides a payment in steps, each of which fills every loan's share up to a sum before the next one starts. What is above
     * the last step is no loan's.
     *
     * @param  non-empty-list<array<int, int>>  $steps  the sums by the loan's place, in the order they are paid
     * @return array<int, int> by the loan's place
     */
    private static function divide(#[SensitiveParameter] int $payment, #[SensitiveParameter] array $steps): array
    {
        $shares = array_map(fn (): int => 0, $steps[0]);

        foreach ($steps as $step) {
            foreach ($step as $place => $upTo) {
                $more = min($payment, max(0, $upTo - $shares[$place]));
                $shares[$place] += $more;
                $payment -= $more;
            }
        }

        return $shares;
    }
}
