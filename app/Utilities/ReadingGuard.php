<?php

declare(strict_types=1);

namespace App\Utilities;

use App\Households\Household;
use Carbon\CarbonImmutable;

/**
 * The one place that decides whether a utility reading may still be written for a month.
 *
 * Seam: a closed month rests on its readings, so once the household can close months (the month feature, Task 6, which
 * creates `cost_months`) this refuses writes to a closed month by aborting with a 409. Until then every month is open and
 * nothing is refused. The controller calls it before it saves.
 */
final class ReadingGuard
{
    /**
     * @param  CarbonImmutable  $month  The first day of the reading's month.
     */
    public static function assertWritable(Household $household, CarbonImmutable $month): void {}
}
