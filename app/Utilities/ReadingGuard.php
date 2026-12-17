<?php

declare(strict_types=1);

namespace App\Utilities;

use App\Costs\CostMonth;
use App\Costs\Exceptions\MonthIsClosed;
use App\Costs\MonthStatus;
use App\Households\Household;
use Carbon\CarbonImmutable;

/**
 * The one place that decides whether a utility reading may still be written for a month: a closed month rests on its
 * readings, so it refuses with a 409 until the month is reopened. An open or a not yet stored month takes them.
 */
final class ReadingGuard
{
    /**
     * @param  CarbonImmutable  $month  The first day of the reading's month.
     *
     * @throws MonthIsClosed when the household has closed the month
     */
    public static function assertWritable(Household $household, CarbonImmutable $month): void
    {
        $closed = CostMonth::query()
            ->where('household_id', $household->id)
            ->where('month', $month->startOfMonth()->toDateString())
            ->where('status', MonthStatus::Closed->value)
            ->exists();

        throw_if($closed, MonthIsClosed::for($month));
    }
}
