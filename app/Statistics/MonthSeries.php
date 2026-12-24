<?php

declare(strict_types=1);

namespace App\Statistics;

/**
 * The overview: every closed month of a range with its total, the part paid from savings, the shared amount, its groups
 * and what the payer and the others carry (`payer_part` + `transfer` = `shared`, as the month page shows), and the same figures
 * added up over the range. `member_id` is the month's only person besides the payer, null when there is not exactly one.
 *
 * The month total is the sum of its groups, which are the sums of its lines, so a total can always be explained line by line.
 * The shared amount is the one the month froze when it closed.
 *
 * @phpstan-type Overview array{months: list<array{month: string, total: int, from_savings: int, shared: int, groups: list<array{name: string, total: int}>, payer_id: int, member_id: int|null, payer_part: int, transfer: int, calculated: int, parts_unrounded: int, overridden: bool, override_reason: string|null}>, totals: array{months: list<string>, total: int, from_savings: int, shared: int, payer_part: int, transfer: int, calculated: int, parts_unrounded: int, overridden_months: list<string>, groups: list<array{name: string, total: int}>}}
 */
final class MonthSeries
{
    /**
     * @return Overview
     */
    public static function load(ClosedMonths $closed, ?MonthRange $range): array
    {
        $empty = ['months' => [], 'totals' => ['months' => [], 'total' => 0, 'from_savings' => 0, 'shared' => 0, 'payer_part' => 0, 'transfer' => 0, 'calculated' => 0, 'parts_unrounded' => 0, 'overridden_months' => [], 'groups' => []]];

        if (! $range instanceof MonthRange) {
            return $empty;
        }

        $groups = GroupSeries::load($closed, $range);
        $months = [];
        $totals = $empty['totals'];
        $groupTotals = [];

        foreach ($closed->inRange($range) as $month) {
            $rows = $groups[$month->key] ?? [];
            $total = array_sum(array_column($rows, 'total'));
            $fromSavings = array_sum(array_column($rows, 'from_savings'));
            $shared = $month->sharedMinor ?? $total - $fromSavings;
            $person = PersonSeries::of($month, $shared, array_sum(array_column($rows, 'parts')));

            $months[] = [
                'month' => $month->key,
                'total' => $total,
                'from_savings' => $fromSavings,
                'shared' => $shared,
                'groups' => array_map(fn (array $group): array => ['name' => $group['name'], 'total' => $group['total']], $rows),
                'payer_id' => $month->payerId,
                'member_id' => count($month->participants) === 1 ? $month->participants[0]->userId : null,
                ...$person,
            ];

            $totals['months'][] = $month->key;
            $totals['total'] += $total;
            $totals['from_savings'] += $fromSavings;
            $totals['shared'] += $shared;
            $totals['payer_part'] += $person['payer_part'];
            $totals['transfer'] += $person['transfer'];
            $totals['calculated'] += $person['calculated'];
            $totals['parts_unrounded'] += $person['parts_unrounded'];

            if ($person['overridden']) {
                $totals['overridden_months'][] = $month->key;
            }

            foreach ($rows as $group) {
                $groupTotals[$group['name']] = ($groupTotals[$group['name']] ?? 0) + $group['total'];
            }
        }

        $totals['groups'] = self::ranked($groupTotals);

        return ['months' => $months, 'totals' => $totals];
    }

    /**
     * Group totals, the largest first and by name among equals.
     *
     * @param  array<string, int>  $totals
     * @return list<array{name: string, total: int}>
     */
    private static function ranked(array $totals): array
    {
        $groups = [];

        foreach ($totals as $name => $total) {
            $groups[] = ['name' => (string) $name, 'total' => $total];
        }

        usort($groups, fn (array $a, array $b): int => [$b['total'], $a['name']] <=> [$a['total'], $b['name']]);

        return $groups;
    }
}
