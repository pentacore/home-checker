<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Money\Money;

/**
 * A projection added up by calendar year, for a page that must not carry a month per row of a hundred years: for each year
 * the interest, the amortisation, the lump sums and the payment (interest plus amortisation) of its months, and the balance
 * at the end of its last month. Exact integer sums, one entry per year that has a month, the first year first.
 */
final readonly class YearlyTotals
{
    /**
     * @return list<array{year: int, months: int, interest: Money, amortisation: Money, lump_sum: Money, payment: Money, balance_end: Money}>
     */
    public static function of(Projection $projection): array
    {
        $years = [];

        foreach ($projection->totals() as $totals) {
            $year = (int) $totals['month']->format('Y');
            $years[$year] ??= ['months' => 0, 'interest' => '0', 'amortisation' => '0', 'lump_sum' => '0', 'balance_end' => '0'];
            $years[$year]['months']++;
            $years[$year]['interest'] = bcadd($years[$year]['interest'], (string) $totals['interest']->minor, 0);
            $years[$year]['amortisation'] = bcadd($years[$year]['amortisation'], (string) $totals['amortisation']->minor, 0);
            $years[$year]['lump_sum'] = bcadd($years[$year]['lump_sum'], (string) $totals['lump_sum']->minor, 0);
            // The months come in order, so the last one seen of a year is its end.
            $years[$year]['balance_end'] = (string) $totals['balance']->minor;
        }

        ksort($years);

        $rows = [];

        foreach ($years as $year => $sums) {
            $rows[] = [
                'year' => $year,
                'months' => $sums['months'],
                'interest' => Money::of((int) $sums['interest'], $projection->currency),
                'amortisation' => Money::of((int) $sums['amortisation'], $projection->currency),
                'lump_sum' => Money::of((int) $sums['lump_sum'], $projection->currency),
                'payment' => Money::of((int) bcadd($sums['interest'], $sums['amortisation'], 0), $projection->currency),
                'balance_end' => Money::of((int) $sums['balance_end'], $projection->currency),
            ];
        }

        return $rows;
    }
}
