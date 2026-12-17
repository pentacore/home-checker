<?php

declare(strict_types=1);

namespace App\Utilities;

use App\Costs\CostItem;
use App\Money\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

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
        return self::estimateFrom(
            $item->readings()
                ->where('month', '<', $month->copy()->startOfMonth()->toDateString())
                ->orderByDesc('month')
                ->limit(self::READINGS)
                ->get(),
            $month,
        );
    }

    /**
     * The estimate of `estimate()` from readings of one item that are already loaded, so that a caller who plans many
     * months or items does not query for each. Any readings of the item in any order and of any month: those in or after
     * `$month` are ignored and the last three before it are averaged. This is the one place the average is made.
     *
     * @param  Collection<int, UtilityReading>|list<UtilityReading>  $readings  Readings of one item, so of one currency.
     */
    public static function estimateFrom(Collection|array $readings, CarbonInterface $month): ?Money
    {
        $first = $month->copy()->startOfMonth()->toDateString();

        $before = array_filter(
            $readings instanceof Collection ? $readings->all() : $readings,
            static fn (UtilityReading $reading): bool => $reading->month->toDateString() < $first,
        );

        // The latest month first: the ones nearest the month say most about it.
        usort($before, static fn (UtilityReading $a, UtilityReading $b): int => strcmp($b->month->toDateString(), $a->month->toDateString()));
        $lastThree = array_slice($before, 0, self::READINGS);

        if ($lastThree === []) {
            return null;
        }

        $sum = '0';

        foreach ($lastThree as $reading) {
            $sum = bcadd($sum, (string) $reading->total_minor, 0);
        }

        // Totals are never negative, so adding a half and cutting the fraction rounds half up.
        $average = bcdiv($sum, (string) count($lastThree), 12);
        $rounded = bcadd($average, '0.5', 0);

        return Money::of((int) $rounded, $lastThree[0]->currency);
    }
}
