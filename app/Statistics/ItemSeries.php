<?php

declare(strict_types=1);

namespace App\Statistics;

/**
 * Each item's base amount month by month over a range, by the item and group names its lines froze: an item that was renamed
 * or moved to another group is one series under its old names and another under its new, and a one-off line is a series under
 * its own name. Two lines with the same names in a month are one point (their sum).
 *
 * A series is sparse: only months in which the item has a line are in it. At most `MAX_ITEMS` series are returned, the
 * largest by total first, and `total_items` and `truncated` say when some were left out.
 *
 * @phpstan-type Items array{total_items: int, truncated: bool, items: list<array{name: string, group: string, months: list<string>, series: list<array{month: string, amount: int}>, first_month: string, last_month: string, first_amount: int, last_amount: int, change: int, change_percent: string|null, total: int}>}
 */
final class ItemSeries
{
    /** The most series one answer holds. */
    public const int MAX_ITEMS = 500;

    /**
     * @return Items
     */
    public static function load(ClosedMonths $closed, ?MonthRange $range, ?string $group = null): array
    {
        if (! $range instanceof MonthRange) {
            return ['total_items' => 0, 'truncated' => false, 'items' => []];
        }

        $query = $closed->linesIn($range)
            ->groupBy('m.month', 'l.group_name', 'l.item_name')
            ->orderBy('m.month')
            ->selectRaw("to_char(m.month, 'YYYY-MM') as month_key, l.group_name, l.item_name, sum(coalesce(l.base_minor, 0)) as amount");

        if ($group !== null) {
            $query->where('l.group_name', $group);
        }

        /** @var array<string, array{name: string, group: string, series: list<array{month: string, amount: int}>, total: int}> $items */
        $items = [];

        foreach ($query->get() as $row) {
            $name = (string) $row->item_name;
            $groupName = (string) $row->group_name;
            $key = $groupName."\0".$name;
            $amount = (int) $row->amount;

            $items[$key] ??= ['name' => $name, 'group' => $groupName, 'series' => [], 'total' => 0];
            $items[$key]['series'][] = ['month' => (string) $row->month_key, 'amount' => $amount];
            $items[$key]['total'] += $amount;
        }

        $items = array_values($items);
        usort($items, fn (array $a, array $b): int => [$b['total'], $a['group'], $a['name']] <=> [$a['total'], $b['group'], $b['name']]);

        return [
            'total_items' => count($items),
            'truncated' => count($items) > self::MAX_ITEMS,
            'items' => array_map(self::item(...), array_slice($items, 0, self::MAX_ITEMS)),
        ];
    }

    /**
     * @param  array{name: string, group: string, series: list<array{month: string, amount: int}>, total: int}  $item
     * @return array{name: string, group: string, months: list<string>, series: list<array{month: string, amount: int}>, first_month: string, last_month: string, first_amount: int, last_amount: int, change: int, change_percent: string|null, total: int}
     */
    private static function item(array $item): array
    {
        $first = $item['series'][0];
        $last = $item['series'][count($item['series']) - 1];

        return [
            'name' => $item['name'],
            'group' => $item['group'],
            'months' => array_column($item['series'], 'month'),
            'series' => $item['series'],
            'first_month' => $first['month'],
            'last_month' => $last['month'],
            'first_amount' => $first['amount'],
            'last_amount' => $last['amount'],
            'change' => $last['amount'] - $first['amount'],
            'change_percent' => Figures::changePercent($first['amount'], $last['amount']),
            'total' => $item['total'],
        ];
    }
}
