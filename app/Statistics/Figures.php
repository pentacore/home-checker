<?php

declare(strict_types=1);

namespace App\Statistics;

/**
 * The few ratios the statistics show, in bcmath and integers only: never a float, so a percentage is the same string
 * on every machine and a large amount keeps its last digit.
 */
final class Figures
{
    /**
     * The change from `$before` to `$after` in percent of `$before`, a string with two decimals rounded half up (away from
     * zero for a fall): `"25.00"`, `"-20.00"`. Null when `$before` is 0, since a change from nothing has no percentage.
     */
    public static function changePercent(int $before, int $after): ?string
    {
        if ($before === 0) {
            return null;
        }

        $change = bcsub((string) $after, (string) $before, 0);
        $hundredths = self::roundedQuotient(bcmul(self::absolute($change), '10000', 0), self::absolute((string) $before));

        return (bccomp($change, '0', 0) < 0 && $hundredths !== '0' ? '-' : '').bcdiv($hundredths, '100', 2);
    }

    /**
     * The average of whole minor units rounded half up to a whole minor unit; null for no amounts.
     *
     * @param  list<int>  $amounts
     */
    public static function average(array $amounts): ?int
    {
        if ($amounts === []) {
            return null;
        }

        $sum = '0';

        foreach ($amounts as $amount) {
            $sum = bcadd($sum, (string) $amount, 0);
        }

        $negative = bccomp($sum, '0', 0) < 0;
        $average = self::roundedQuotient(self::absolute($sum), (string) count($amounts));

        return (int) ($negative ? '-'.$average : $average);
    }

    /**
     * @param  numeric-string  $number
     * @return numeric-string
     */
    private static function absolute(string $number): string
    {
        return bccomp($number, '0', 0) < 0 ? bcsub('0', $number, 0) : bcadd($number, '0', 0);
    }

    /**
     * `$numerator / $denominator` for non-negative whole numbers, rounded half up to a whole number: floor((2n + d) / 2d).
     *
     * @param  numeric-string  $numerator
     * @param  numeric-string  $denominator
     * @return numeric-string
     */
    private static function roundedQuotient(string $numerator, string $denominator): string
    {
        return bcdiv(bcadd(bcmul($numerator, '2', 0), $denominator, 0), bcmul($denominator, '2', 0), 0);
    }
}
