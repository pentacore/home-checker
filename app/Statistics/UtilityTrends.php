<?php

declare(strict_types=1);

namespace App\Statistics;

use App\Costs\MonthKey;
use App\Utilities\UsedMonth;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The utilities (electricity, water and the like) over a range of closed months: for each utility item the month's reading,
 * with its inputs (kWh, quantity, prices) and the total computed when it was saved, next to the amount the closed month's line
 * counted, and the average of each over the range.
 *
 * Only months the household closed count, so the reading of an open month is left out. An item is one series by its id and
 * goes by the name its latest closed line froze (its current name when it has none). A series is sparse: a month appears
 * when it has a reading or a line. Both go by the month the cost counts in; a reading also says which month the utility was
 * used in, which is the month before for one that is paid the month after.
 *
 * @phpstan-type Utilities array{months: list<string>, items: list<array{item_id: int, name: string, group: string, kind: string, unit: string|null, currency: string, months: list<string>, readings: list<array{month: string, used_month: string, inputs: array<string, mixed>, total: int}>, amounts: list<array{month: string, amount: int}>, average_amount: int|null, average_reading_total: int|null}>}
 */
final class UtilityTrends
{
    /**
     * @return Utilities
     */
    public static function load(ClosedMonths $closed, ?MonthRange $range): array
    {
        if (! $range instanceof MonthRange) {
            return ['months' => [], 'items' => []];
        }

        $bounds = [$range->from->toDateString(), $range->to->toDateString()];

        $lines = $closed->lines()
            ->join('cost_items as i', 'i.id', '=', 'l.cost_item_id')
            ->join('cost_groups as g', 'g.id', '=', 'i.cost_group_id')
            ->whereNotNull('i.utility_kind')
            ->whereBetween('m.month', $bounds)
            ->orderBy('m.month')
            ->selectRaw("l.cost_item_id, to_char(m.month, 'YYYY-MM') as month_key, coalesce(l.base_minor, 0) as amount, l.item_name, l.group_name, i.name as current_name, g.name as current_group, i.utility_kind, i.utility_unit, i.currency")
            ->get();

        $readings = DB::table('utility_readings as r')
            ->join('cost_items as i', 'i.id', '=', 'r.cost_item_id')
            ->join('cost_groups as g', 'g.id', '=', 'i.cost_group_id')
            ->joinSub($closed->months()->select('m.month'), 'm', fn ($join) => $join->on('m.month', '=', 'r.month'))
            ->where('i.household_id', $closed->household->id)
            ->whereNotNull('i.utility_kind')
            ->whereBetween('r.month', $bounds)
            ->orderBy('r.month')
            ->selectRaw("r.cost_item_id, to_char(r.month, 'YYYY-MM') as month_key, r.inputs, r.total_minor, i.paid_month_after, i.name as current_name, g.name as current_group, i.utility_kind, i.utility_unit, i.currency")
            ->get();

        /** @var array<int, array{item_id: int, name: string, group: string, kind: string, unit: string|null, currency: string, readings: list<array{month: string, used_month: string, inputs: array<string, mixed>, total: int}>, amounts: list<array{month: string, amount: int}>}> $items */
        $items = [];

        foreach ($readings as $row) {
            $id = (int) $row->cost_item_id;
            $items[$id] ??= self::start($row);
            $inputs = json_decode((string) $row->inputs, true);
            $month = (string) $row->month_key;
            $items[$id]['readings'][] = [
                'month' => $month,
                'used_month' => MonthKey::format(UsedMonth::of(MonthKey::parse($month), (bool) $row->paid_month_after)),
                'inputs' => is_array($inputs) ? $inputs : [],
                'total' => (int) $row->total_minor,
            ];
        }

        foreach ($lines as $row) {
            $id = (int) $row->cost_item_id;
            $items[$id] ??= self::start($row);
            // Ordered by month, so the last line is the latest one: its names are the ones to show.
            $items[$id]['name'] = (string) $row->item_name;
            $items[$id]['group'] = (string) $row->group_name;
            $items[$id]['amounts'][] = ['month' => (string) $row->month_key, 'amount' => (int) $row->amount];
        }

        $allMonths = [];
        $result = [];

        foreach ($items as $item) {
            $months = array_values(array_unique([...array_column($item['readings'], 'month'), ...array_column($item['amounts'], 'month')]));
            sort($months);
            $allMonths = [...$allMonths, ...$months];

            $result[] = [
                ...$item,
                'months' => $months,
                'average_amount' => Figures::average(array_column($item['amounts'], 'amount')),
                'average_reading_total' => Figures::average(array_column($item['readings'], 'total')),
            ];
        }

        usort($result, fn (array $a, array $b): int => [$a['group'], $a['name'], $a['item_id']] <=> [$b['group'], $b['name'], $b['item_id']]);
        $allMonths = array_values(array_unique($allMonths));
        sort($allMonths);

        return ['months' => $allMonths, 'items' => $result];
    }

    /**
     * An item's series before any reading or line is put in it: its current names and what it is.
     *
     * @return array{item_id: int, name: string, group: string, kind: string, unit: string|null, currency: string, readings: list<never>, amounts: list<never>}
     */
    private static function start(stdClass $row): array
    {
        return [
            'item_id' => (int) $row->cost_item_id,
            'name' => (string) $row->current_name,
            'group' => (string) $row->current_group,
            'kind' => (string) $row->utility_kind,
            'unit' => is_string($row->utility_unit) ? $row->utility_unit : null,
            'currency' => (string) $row->currency,
            'readings' => [],
            'amounts' => [],
        ];
    }
}
