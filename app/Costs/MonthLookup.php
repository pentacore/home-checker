<?php

declare(strict_types=1);

namespace App\Costs;

use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Currency\RateUnavailable;
use App\Households\Household;
use Carbon\CarbonImmutable;

/**
 * Finds a month of a household as it is shown: the stored month when the household has opened it, else the month
 * calculated from the rules, which stores nothing.
 */
final class MonthLookup
{
    /**
     * The stored month that starts on the given first day, with what showing it needs; null while it is not opened.
     */
    public static function stored(Household $household, CarbonImmutable $month): ?CostMonth
    {
        return $household->costMonths()
            ->with(['payer', 'partner', 'lines.item'])
            ->where('month', $month->toDateString())
            ->first();
    }

    /**
     * The month that starts on the given first day: as it is stored, or planned when it is not.
     *
     * @throws MonthCannotBePlanned when the household is not set up to plan or split the month
     * @throws RateUnavailable when a foreign amount of a planned month has no rate today
     */
    public static function view(Household $household, CarbonImmutable $month): MonthView
    {
        $stored = self::stored($household, $month);

        return $stored instanceof CostMonth
            ? StoredMonthView::of($stored)
            : MonthView::fromPlanned(MonthPlanner::for($household)->plan($month));
    }
}
