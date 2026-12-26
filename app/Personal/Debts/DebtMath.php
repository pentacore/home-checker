<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Costs\LineConverter;
use App\Money\Currencies;
use Carbon\CarbonImmutable;
use Closure;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * What the projections of debts have in common: percents of whole minor units, and months as numbers.
 */
final class DebtMath
{
    /** 2 x 12 x 100 x 10 000: twice what a yearly percent of four decimals is divided by for a month. */
    public const string MONTHLY = '24000000';

    /** 2 x 100 x 10 000: twice what a percent of four decimals is divided by. */
    public const string WHOLE = '2000000';

    /**
     * A percent of an amount, rounded half up to a whole minor unit. The percent counts as ten thousandths, so all is done in
     * integers.
     *
     * @param  numeric-string  $twiceDivisor  twice what the amount times the ten thousandths is divided by
     */
    public static function part(#[SensitiveParameter] int $minor, #[SensitiveParameter] string $percent, string $twiceDivisor): int
    {
        $tenThousandths = bcmul(self::decimal($percent), '10000', 0);
        $twice = bcmul(bcmul((string) $minor, $tenThousandths, 0), '2', 0);

        // Twice the fraction plus one half, over twice the divisor: bcdiv truncates, which is then the rounding.
        return (int) bcdiv(bcadd($twice, bcdiv($twiceDivisor, '2', 0), 0), $twiceDivisor, 0);
    }

    /**
     * @return numeric-string
     */
    public static function decimal(#[SensitiveParameter] string $percent): string
    {
        throw_if(preg_match('/^\d+(\.\d{1,4})?$/D', $percent) !== 1 || ! is_numeric($percent), InvalidArgumentException::class, 'A percent is a decimal number with at most four decimals.');

        return $percent;
    }

    /**
     * The month as a number that grows by one a month.
     */
    public static function index(CarbonImmutable $month): int
    {
        return $month->year * 12 + $month->month;
    }

    /**
     * The month with this number: the inverse of `index()`.
     */
    public static function month(int $index): CarbonImmutable
    {
        return CarbonImmutable::parse(sprintf('%04d-%02d-01', intdiv($index - 1, 12), ($index - 1) % 12 + 1));
    }

    /**
     * @template T of DebtRate|DebtPlan|LoanRate
     *
     * @param  list<T>  $entries
     * @return list<T> the earliest first
     */
    public static function byMonth(#[SensitiveParameter] array $entries): array
    {
        usort($entries, fn (DebtRate|DebtPlan|LoanRate $a, DebtRate|DebtPlan|LoanRate $b): int => $a->from <=> $b->from);

        return $entries;
    }

    /**
     * @template T of DebtRate|DebtPlan|LoanRate
     *
     * @param  list<T>  $entries
     * @return array<int, T> by the number of the month each starts in; the one in force in the first month starts there
     */
    public static function startingAt(#[SensitiveParameter] array $entries, int $first): array
    {
        $starting = [];

        foreach (self::byMonth($entries) as $entry) {
            $starting[max($first, self::index($entry->from))] = $entry;
        }

        return $starting;
    }

    /**
     * @param  array<string, int>  $months  by month (`Y-m`)
     * @return array<int, int> by the month's number
     */
    public static function byIndex(#[SensitiveParameter] array $months): array
    {
        $byIndex = [];

        foreach ($months as $month => $minor) {
            [$year, $number] = explode('-', $month);
            $byIndex[(int) $year * 12 + (int) $number] = $minor;
        }

        return $byIndex;
    }

    /**
     * The lowest amount in whole units of the currency that pays a debt off; null when not even four times the largest debt
     * does.
     *
     * @param  int  $owedMinor  where the search starts: mostly enough at once, but interest and fee may ask for more
     * @param  Closure(int): bool  $paysOff  whether an amount in minor units does; every higher one does too
     */
    public static function lowestAmount(#[SensitiveParameter] int $owedMinor, string $currency, Closure $paysOff): ?int
    {
        $unit = 10 ** Currencies::fractionDigits($currency);
        $low = 0;
        $high = max(1, intdiv($owedMinor, $unit));

        while (! $paysOff($high * $unit)) {
            if ($high * $unit > 4 * LineConverter::MAX_BASE_MINOR) {
                return null;
            }

            $low = $high;
            $high *= 2;
        }

        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);

            if ($paysOff($middle * $unit)) {
                $high = $middle;
            } else {
                $low = $middle;
            }
        }

        return $high * $unit;
    }
}
