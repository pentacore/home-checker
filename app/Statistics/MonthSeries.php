<?php

declare(strict_types=1);

namespace App\Statistics;

/**
 * The overview: every closed month of a range with its total, the part paid from savings, the shared amount, its groups
 * and what each person who took part carries of it (the amounts add up to `shared`, as the month page shows), and the same
 * figures added up over the range. `people` names everyone who took part in the range, and `members` lists them in that order.
 *
 * The month total is the sum of its groups, which are the sums of its lines, so a total can always be explained line by line.
 * The shared amount is the one the month froze when it closed.
 *
 * @phpstan-import-type Person from PersonSeries
 *
 * @phpstan-type MemberMonth array{member_id: int, role: 'payer'|'share'|'fixed', amount: int, calculated: int|null, parts_unrounded: int|null, overridden: bool, override_reason: string|null}
 * @phpstan-type MemberTotal array{member_id: int, amount: int, calculated: int|null, parts_unrounded: int|null, overridden_months: list<string>}
 * @phpstan-type Overview array{people: list<array{member_id: int, name: string}>, months: list<array{month: string, total: int, from_savings: int, shared: int, groups: list<array{name: string, total: int}>, payer_id: int, members: list<MemberMonth>}>, totals: array{months: list<string>, total: int, from_savings: int, shared: int, members: list<MemberTotal>, groups: list<array{name: string, total: int}>}}
 */
final class MonthSeries
{
    /**
     * @return Overview
     */
    public static function load(ClosedMonths $closed, ?MonthRange $range, HouseholdParties $parties): array
    {
        $totals = ['months' => [], 'total' => 0, 'from_savings' => 0, 'shared' => 0, 'members' => [], 'groups' => []];

        if (! $range instanceof MonthRange) {
            return ['people' => [], 'months' => [], 'totals' => $totals];
        }

        $groups = GroupSeries::load($closed, $range);
        $months = [];
        $persons = [];
        $groupTotals = [];

        foreach ($closed->inRange($range) as $month) {
            $rows = $groups[$month->key] ?? [];
            $total = array_sum(array_column($rows, 'total'));
            $fromSavings = array_sum(array_column($rows, 'from_savings'));
            $shared = $month->sharedMinor ?? $total - $fromSavings;

            $months[] = [
                'month' => $month->key,
                'total' => $total,
                'from_savings' => $fromSavings,
                'shared' => $shared,
                'groups' => array_map(fn (array $group): array => ['name' => $group['name'], 'total' => $group['total']], $rows),
                'payer_id' => $month->payerId,
            ];
            $persons[] = PersonSeries::of($month, $shared);

            $totals['months'][] = $month->key;
            $totals['total'] += $total;
            $totals['from_savings'] += $fromSavings;
            $totals['shared'] += $shared;

            foreach ($rows as $group) {
                $groupTotals[$group['name']] = ($groupTotals[$group['name']] ?? 0) + $group['total'];
            }
        }

        $totals['groups'] = self::ranked($groupTotals);
        $people = $parties->people(array_values(array_unique(array_merge([], ...array_map(array_keys(...), $persons)))));
        $ids = array_column($people, 'member_id');

        foreach ($months as $index => $month) {
            $months[$index]['members'] = self::inOrder($ids, $persons[$index]);
        }

        $totals['members'] = array_map(fn (int $id): array => self::total($id, $months), $ids);

        return ['people' => $people, 'months' => $months, 'totals' => $totals];
    }

    /**
     * The people of a month in the order of the range's people.
     *
     * @param  list<int>  $ids
     * @param  array<int, Person>  $persons
     * @return list<MemberMonth>
     */
    private static function inOrder(array $ids, array $persons): array
    {
        $members = [];

        foreach ($ids as $id) {
            if (isset($persons[$id])) {
                $members[] = ['member_id' => $id, ...$persons[$id]];
            }
        }

        return $members;
    }

    /**
     * One person's months added up. `calculated` and `parts_unrounded` count the months the person transferred in; they stay
     * null for someone who paid the bills in every month they took part in.
     *
     * @param  list<array{month: string, members: list<MemberMonth>}>  $months
     * @return MemberTotal
     */
    private static function total(int $id, array $months): array
    {
        $total = ['member_id' => $id, 'amount' => 0, 'calculated' => null, 'parts_unrounded' => null, 'overridden_months' => []];

        foreach ($months as $month) {
            foreach ($month['members'] as $member) {
                if ($member['member_id'] !== $id) {
                    continue;
                }

                $total['amount'] += $member['amount'];

                if ($member['calculated'] !== null) {
                    $total['calculated'] = ($total['calculated'] ?? 0) + $member['calculated'];
                    $total['parts_unrounded'] = ($total['parts_unrounded'] ?? 0) + $member['parts_unrounded'];
                }

                if ($member['overridden']) {
                    $total['overridden_months'][] = $month['month'];
                }
            }
        }

        return $total;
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
