<?php

declare(strict_types=1);

namespace App\Costs;

use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Currency\RateUnavailable;
use App\Households\Household;
use App\Households\MemberIncome;
use Carbon\CarbonImmutable;

/**
 * The months ahead of a household as its rules calculate them: the one lookup behind the API's forecast and the
 * forecast page, so neither can show something the other would not.
 */
final class Forecast
{
    /**
     * The household month by month from `$first` (a first day of a month) for `$count` months. A month the household
     * has opened is shown as it is stored; every other month is planned from the rules and stores nothing. The household
     * need only be ready for planning when there is a month to plan.
     *
     * @return list<MonthView>
     *
     * @throws MonthCannotBePlanned when the household is not set up to plan or split a month
     * @throws RateUnavailable when a foreign amount of a planned month has no rate today
     */
    public static function months(Household $household, CarbonImmutable $first, int $count): array
    {
        $last = $first->addMonthsNoOverflow($count - 1);

        $stored = $household->costMonths()
            ->with(['payer', 'partner', 'lines.item'])
            ->whereBetween('month', [$first->toDateString(), $last->toDateString()])
            ->get()
            ->keyBy(fn (CostMonth $month): string => $month->month->toDateString());
        $incomes = $stored->isEmpty() ? null : MemberIncome::query()->whereIn('user_id', $household->members()->select('id'))->get();
        $planner = null;
        $months = [];

        foreach (range(0, $count - 1) as $offset) {
            $month = $first->addMonthsNoOverflow($offset);
            $storedMonth = $stored->get($month->toDateString());

            if ($storedMonth instanceof CostMonth) {
                $months[] = StoredMonthView::of($storedMonth, $incomes);

                continue;
            }

            $planner ??= MonthPlanner::for($household);
            $months[] = MonthView::fromPlanned($planner->plan($month));
        }

        return $months;
    }
}
