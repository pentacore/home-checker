<?php

declare(strict_types=1);

namespace App\Statistics;

use Carbon\CarbonImmutable;

/**
 * What changed between a closed month and the latest closed month: each item's effective base amount in the two, by the
 * item and group names the lines froze, classed as `increased`, `decreased`, `unchanged`, `new` (only in the later month) or
 * `ended` (only in the earlier one). Months in between are not read.
 *
 * An item that is in both months with a different base amount is `increased` or `decreased` even when it only moved through
 * the exchange rate; `rate_only` says so: the same amount in the item's own currency (a currency other than SEK) on
 * both sides, with only the rate between them different. An item missing from a month counts 0 there.
 *
 * @phpstan-type Changes array{since: string, latest: string|null, rows: list<array{name: string, group: string, before: int, after: int, change: int, change_percent: string|null, status: ChangeStatus, rate_only: bool, months: list<string>}>, total_before: int, total_after: int, total_change: int}
 */
final class ChangesSince
{
    /**
     * @return Changes
     */
    public static function between(ClosedMonths $closed, CarbonImmutable $since): array
    {
        $latest = $closed->latest();
        $sinceKey = ClosedMonths::key($since);

        if (! $latest instanceof CarbonImmutable) {
            return ['since' => $sinceKey, 'latest' => null, 'rows' => [], 'total_before' => 0, 'total_after' => 0, 'total_change' => 0];
        }

        $latestKey = ClosedMonths::key($latest);

        $lines = $closed->lines()
            ->whereIn('m.month', array_values(array_unique([$since->toDateString(), $latest->toDateString()])))
            ->groupBy('m.month', 'l.group_name', 'l.item_name')
            ->selectRaw("to_char(m.month, 'YYYY-MM') as month_key, l.group_name, l.item_name, sum(coalesce(l.base_minor, 0)) as base, sum(coalesce(l.actual_minor, l.planned_minor)) as original, min(l.currency) as currency, max(l.currency) as other_currency")
            ->get();

        /** @var array<string, array{name: string, group: string, before: array{base: int, original: int, currency: string|null}|null, after: array{base: int, original: int, currency: string|null}|null}> $items */
        $items = [];

        foreach ($lines as $line) {
            $key = $line->group_name."\0".$line->item_name;
            $side = [
                'base' => (int) $line->base,
                'original' => (int) $line->original,
                // Lines of one item in two currencies in a month have no one currency.
                'currency' => $line->currency === $line->other_currency ? (string) $line->currency : null,
            ];

            $items[$key] ??= ['name' => (string) $line->item_name, 'group' => (string) $line->group_name, 'before' => null, 'after' => null];

            if ($line->month_key === $sinceKey) {
                $items[$key]['before'] = $side;
            }

            if ($line->month_key === $latestKey) {
                $items[$key]['after'] = $side;
            }
        }

        $rows = [];
        $totalBefore = 0;
        $totalAfter = 0;

        foreach ($items as $item) {
            $before = $item['before']['base'] ?? 0;
            $after = $item['after']['base'] ?? 0;
            $status = self::status($item['before'], $item['after']);

            $rows[] = [
                'name' => $item['name'],
                'group' => $item['group'],
                'before' => $before,
                'after' => $after,
                'change' => $after - $before,
                'change_percent' => Figures::changePercent($before, $after),
                'status' => $status,
                'rate_only' => self::rateOnly($status, $item['before'], $item['after']),
                'months' => [$sinceKey, $latestKey],
            ];
            $totalBefore += $before;
            $totalAfter += $after;
        }

        usort($rows, fn (array $a, array $b): int => [abs($b['change']), $a['group'], $a['name']] <=> [abs($a['change']), $b['group'], $b['name']]);

        return ['since' => $sinceKey, 'latest' => $latestKey, 'rows' => $rows, 'total_before' => $totalBefore, 'total_after' => $totalAfter, 'total_change' => $totalAfter - $totalBefore];
    }

    /**
     * @param  array{base: int, original: int, currency: string|null}|null  $before
     * @param  array{base: int, original: int, currency: string|null}|null  $after
     */
    private static function status(?array $before, ?array $after): ChangeStatus
    {
        return match (true) {
            $before === null => ChangeStatus::New,
            $after === null => ChangeStatus::Ended,
            $after['base'] > $before['base'] => ChangeStatus::Increased,
            $after['base'] < $before['base'] => ChangeStatus::Decreased,
            default => ChangeStatus::Unchanged,
        };
    }

    /**
     * @param  array{base: int, original: int, currency: string|null}|null  $before
     * @param  array{base: int, original: int, currency: string|null}|null  $after
     */
    private static function rateOnly(ChangeStatus $status, ?array $before, ?array $after): bool
    {
        if (! in_array($status, [ChangeStatus::Increased, ChangeStatus::Decreased], true) || $before === null || $after === null) {
            return false;
        }

        return $before['currency'] !== null
            && $before['currency'] === $after['currency']
            && $before['original'] === $after['original'];
    }
}
