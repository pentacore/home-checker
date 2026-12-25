<?php

declare(strict_types=1);

namespace App\Personal;

use App\Costs\Exceptions\MonthIsClosed;
use App\Costs\MonthStatus;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * What a closed personal month refuses beside its own lines. Call it with the owner's row locked (`OwnerLock`).
 */
final class ClosedMonths
{
    /**
     * Locks the months the days are in, those that are stored, in month order.
     *
     * @throws MonthIsClosed for the first of them that is closed
     */
    public static function refuse(User $owner, CarbonImmutable ...$days): void
    {
        $firsts = array_map(fn (CarbonImmutable $day): string => $day->startOfMonth()->toDateString(), $days);
        $months = $owner->personalMonths()->whereIn('month', $firsts)->orderBy('month')->lockForUpdate()->get();
        $closed = $months->firstWhere('status', MonthStatus::Closed);

        if ($closed instanceof PersonalMonth) {
            throw MonthIsClosed::for($closed->month);
        }
    }
}
