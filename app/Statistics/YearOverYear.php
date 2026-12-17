<?php

declare(strict_types=1);

namespace App\Statistics;

use Carbon\CarbonImmutable;

/**
 * A calendar year against the year before it, month by month, over the months that are closed in both years: a month closed in
 * only one of them is left out of every figure, and `months_compared` says how many were compared. The group figures are
 * sums over those months only, by the group names the lines froze, so they add up to the difference of the totals.
 *
 * @phpstan-type Comparison array{year: int|null, previous_year: int|null, months_compared: int, months: list<array{month: string, previous_month: string, total: int, previous_total: int, difference: int, change_percent: string|null}>, groups: list<array{name: string, total: int, previous_total: int, difference: int, change_percent: string|null}>, totals: array{months: list<string>, previous_months: list<string>, total: int, previous_total: int, difference: int, change_percent: string|null}}
 */
final class YearOverYear
{
    /**
     * @return Comparison
     */
    public static function compare(ClosedMonths $closed, ?int $year): array
    {
        $year ??= $closed->latest()?->year;

        if ($year === null) {
            return self::none();
        }

        $range = MonthRange::between(CarbonImmutable::create($year - 1, 1, 1), CarbonImmutable::create($year, 12, 1), 'year');
        $closedKeys = array_column($closed->inRange($range), 'key');
        $groups = GroupSeries::load($closed, $range);

        $months = [];
        $currentKeys = [];
        $previousKeys = [];
        $perGroup = [];
        $total = 0;
        $previousTotal = 0;

        foreach (range(1, 12) as $number) {
            $key = sprintf('%d-%02d', $year, $number);
            $previousKey = sprintf('%d-%02d', $year - 1, $number);

            if (! in_array($key, $closedKeys, true) || ! in_array($previousKey, $closedKeys, true)) {
                continue;
            }

            $monthTotal = array_sum(array_column($groups[$key] ?? [], 'total'));
            $previousMonthTotal = array_sum(array_column($groups[$previousKey] ?? [], 'total'));

            $months[] = [
                'month' => $key,
                'previous_month' => $previousKey,
                'total' => $monthTotal,
                'previous_total' => $previousMonthTotal,
                'difference' => $monthTotal - $previousMonthTotal,
                'change_percent' => Figures::changePercent($previousMonthTotal, $monthTotal),
            ];
            $currentKeys[] = $key;
            $previousKeys[] = $previousKey;
            $total += $monthTotal;
            $previousTotal += $previousMonthTotal;

            foreach ($groups[$key] ?? [] as $group) {
                $perGroup[$group['name']]['total'] = ($perGroup[$group['name']]['total'] ?? 0) + $group['total'];
            }

            foreach ($groups[$previousKey] ?? [] as $group) {
                $perGroup[$group['name']]['previous_total'] = ($perGroup[$group['name']]['previous_total'] ?? 0) + $group['total'];
            }
        }

        $rows = [];

        foreach ($perGroup as $name => $figures) {
            $current = $figures['total'] ?? 0;
            $previous = $figures['previous_total'] ?? 0;
            $rows[] = ['name' => (string) $name, 'total' => $current, 'previous_total' => $previous, 'difference' => $current - $previous, 'change_percent' => Figures::changePercent($previous, $current)];
        }

        usort($rows, fn (array $a, array $b): int => [$b['total'], $a['name']] <=> [$a['total'], $b['name']]);

        return [
            'year' => $year,
            'previous_year' => $year - 1,
            'months_compared' => count($months),
            'months' => $months,
            'groups' => $rows,
            'totals' => [
                'months' => $currentKeys,
                'previous_months' => $previousKeys,
                'total' => $total,
                'previous_total' => $previousTotal,
                'difference' => $total - $previousTotal,
                'change_percent' => Figures::changePercent($previousTotal, $total),
            ],
        ];
    }

    /**
     * The answer for a household with no closed month at all.
     *
     * @return array{year: null, previous_year: null, months_compared: int, months: list<never>, groups: list<never>, totals: array{months: list<never>, previous_months: list<never>, total: int, previous_total: int, difference: int, change_percent: null}}
     */
    private static function none(): array
    {
        return ['year' => null, 'previous_year' => null, 'months_compared' => 0, 'months' => [], 'groups' => [], 'totals' => ['months' => [], 'previous_months' => [], 'total' => 0, 'previous_total' => 0, 'difference' => 0, 'change_percent' => null]];
    }
}
