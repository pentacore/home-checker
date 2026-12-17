<?php

declare(strict_types=1);

namespace App\Costs;

use App\Costs\Exceptions\MonthIsClosed;

/**
 * Takes the lock every change to a month's figures goes through. A request that loaded the month earlier is stale by the
 * time it has the lock, so the month is read again under it: that is what makes a close that races a change, or another
 * close, end with one winner and a 409 instead of two writers on the same month.
 *
 * Call inside a transaction: the lock lasts until it ends.
 */
final class MonthLock
{
    /**
     * The month as it is stored now, locked, with its household.
     */
    public static function acquire(CostMonth $month): CostMonth
    {
        return CostMonth::query()->with('household')->whereKey($month->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * The month as it is stored now, locked, and open.
     *
     * @throws MonthIsClosed when it has been closed, by now
     */
    public static function open(CostMonth $month): CostMonth
    {
        $locked = self::acquire($month);

        throw_unless($locked->status === MonthStatus::Open, MonthIsClosed::for($locked->month));

        return $locked;
    }
}
