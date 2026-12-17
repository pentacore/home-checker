<?php

declare(strict_types=1);

namespace App\Utilities;

use App\Costs\CostItem;
use App\Money\Money;
use Carbon\CarbonInterface;

/**
 * Estimates what a utility costs in a month that has no reading yet: the average of the item's last three readings
 * before it.
 */
final class UtilityEstimator
{
    private const int READINGS = 3;

    /**
     * The average total of the last three readings before `$month`, rounded half up to a whole minor unit; null when
     * the item has none. Readings in or after the month are ignored.
     */
    public static function estimate(CostItem $item, CarbonInterface $month): ?Money
    {
        $readings = $item->readings()
            ->where('month', '<', $month->copy()->startOfMonth()->toDateString())
            ->orderByDesc('month')
            ->limit(self::READINGS)
            ->get();

        if ($readings->isEmpty()) {
            return null;
        }

        $sum = '0';

        foreach ($readings as $reading) {
            $sum = bcadd($sum, (string) $reading->total_minor, 0);
        }

        // Totals are never negative, so adding a half and cutting the fraction rounds half up.
        $average = bcdiv($sum, (string) $readings->count(), 12);
        $rounded = bcadd($average, '0.5', 0);

        return Money::of((int) $rounded, $item->currency);
    }
}
