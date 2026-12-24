<?php

declare(strict_types=1);

namespace App\Statistics;

/**
 * What each cost group counted in each closed month of a range, from the group names the lines froze (a group that was
 * renamed or an item that moved to another group still counts where it was then): one grouped query for any range.
 *
 * All figures are the frozen base-currency amounts in minor units. `from_savings` is the part of the total paid from
 * savings (never more than a line cost) and `parts` the sum of the frozen parts of everyone but
 * the payer.
 */
final class GroupSeries
{
    /**
     * The groups of every month that has lines, the largest first within a month, then by name. A month with no lines is not in
     * the answer.
     *
     * @return array<string, list<array{name: string, total: int, from_savings: int, parts: int}>> by month as `YYYY-MM`
     */
    public static function load(ClosedMonths $closed, MonthRange $range): array
    {
        $rows = $closed->linesIn($range)
            ->groupBy('m.month', 'l.group_name')
            ->orderBy('m.month')
            ->orderBy('l.group_name')
            ->selectRaw("to_char(m.month, 'YYYY-MM') as month_key, l.group_name, sum(coalesce(l.base_minor, 0)) as total, sum(least(l.from_savings_minor, coalesce(l.base_minor, 0))) as from_savings, sum(coalesce((select sum(s.part_minor) from cost_month_line_shares as s where s.cost_month_line_id = l.id), 0)) as parts")
            ->get();

        $months = [];

        foreach ($rows as $row) {
            $months[(string) $row->month_key][] = [
                'name' => (string) $row->group_name,
                'total' => (int) $row->total,
                'from_savings' => (int) $row->from_savings,
                'parts' => (int) $row->parts,
            ];
        }

        foreach ($months as $key => $groups) {
            usort($groups, fn (array $a, array $b): int => [$b['total'], $a['name']] <=> [$a['total'], $b['name']]);
            $months[$key] = $groups;
        }

        return $months;
    }
}
