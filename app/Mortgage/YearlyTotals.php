<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Money\Money;

/**
 * A projection added up by calendar year, for a page that must not carry a month per row of a hundred years: for each year
 * the interest, the amortisation and the lump sums of its months, what was paid in all (interest plus amortisation plus lump
 * sums), the balance the year starts with and the balance at the end of its last month. Exact integer sums, one entry per year
 * that has a month, the first year first.
 *
 * A year reconciles line by line: `balance_start - amortisation - lump_sum = balance_end`. The balance a year starts with is
 * the balance the year before ended with plus the balance of every part that opens during the year, so the first year starts
 * with what the loan parts were opened with.
 */
final readonly class YearlyTotals
{
    /**
     * @return list<array{year: int, months: int, balance_start: Money, interest: Money, amortisation: Money, lump_sum: Money, paid: Money, balance_end: Money}>
     */
    public static function of(Projection $projection): array
    {
        $years = [];
        $opened = [];
        $seen = [];

        // The balance each part is opened with, in the year of its first month.
        foreach ($projection->months as $row) {
            if (isset($seen[$row->partId])) {
                continue;
            }

            $seen[$row->partId] = true;
            $year = (int) $row->month->format('Y');
            $opened[$year] = bcadd($opened[$year] ?? '0', (string) $row->balanceStart->minor, 0);
        }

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
        $carried = '0';

        foreach ($years as $year => $sums) {
            $start = bcadd($carried, $opened[$year] ?? '0', 0);
            $carried = $sums['balance_end'];
            $rows[] = [
                'year' => $year,
                'months' => $sums['months'],
                'balance_start' => Money::of((int) $start, $projection->currency),
                'interest' => Money::of((int) $sums['interest'], $projection->currency),
                'amortisation' => Money::of((int) $sums['amortisation'], $projection->currency),
                'lump_sum' => Money::of((int) $sums['lump_sum'], $projection->currency),
                'paid' => Money::of((int) bcadd(bcadd($sums['interest'], $sums['amortisation'], 0), $sums['lump_sum'], 0), $projection->currency),
                'balance_end' => Money::of((int) $sums['balance_end'], $projection->currency),
            ];
        }

        return $rows;
    }
}
