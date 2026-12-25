<?php

declare(strict_types=1);

namespace App\Utilities;

use Carbon\CarbonImmutable;

/**
 * The one place that derives the month a utility was used in from the month its cost counts in: the month before it for a
 * utility that is paid the month after it is used, the same month for any other. It is never stored, and no amount is
 * found by it: readings, lines and estimates all go by the month the cost counts in.
 */
final class UsedMonth
{
    /**
     * @param  CarbonImmutable  $month  Any day in the month the cost counts in.
     * @return CarbonImmutable The first day of the month of use.
     */
    public static function of(CarbonImmutable $month, bool $paidMonthAfter): CarbonImmutable
    {
        $first = $month->startOfMonth();

        return $paidMonthAfter ? $first->subMonthNoOverflow() : $first;
    }
}
