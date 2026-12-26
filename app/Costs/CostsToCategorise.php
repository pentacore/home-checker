<?php

declare(strict_types=1);

namespace App\Costs;

use App\Households\Household;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * What a household has that a category can be chosen for: its recurring costs, and the lines made by hand in its months. The
 * line of a cost goes by the cost. What has none comes first, then by name; a line comes by month, the latest first.
 */
final class CostsToCategorise
{
    /**
     * @return array{costs: list<array{id: int, name: string, group: string, category_id: int|null}>, lines: list<array{id: int, name: string, month: string, category_id: int|null}>}
     */
    public static function of(Household $household): array
    {
        return ['costs' => self::costs($household), 'lines' => self::lines($household)];
    }

    /**
     * @return list<array{id: int, name: string, group: string, category_id: int|null}>
     */
    private static function costs(Household $household): array
    {
        return array_values($household->costItems()
            ->with('group')
            ->orderByRaw('category_id IS NOT NULL')->orderByRaw('lower(name)')->orderBy('id')
            ->get(['id', 'cost_group_id', 'name', 'category_id'])
            ->map(fn (CostItem $item): array => ['id' => $item->id, 'name' => $item->name, 'group' => $item->group->name, 'category_id' => $item->category_id])
            ->all());
    }

    /**
     * @return list<array{id: int, name: string, month: string, category_id: int|null}>
     */
    private static function lines(Household $household): array
    {
        return array_values(CostMonthLine::query()
            ->whereHas('month', fn (Builder $month): Builder => $month->where('household_id', $household->id))
            ->whereNull('cost_item_id')
            ->with(['month' => fn (Relation $month): Relation => $month->select(['id', 'month'])])
            ->orderByRaw('category_id IS NOT NULL')
            ->orderByDesc(CostMonth::query()->select('month')->whereColumn('cost_months.id', 'cost_month_lines.cost_month_id'))
            ->orderByRaw('lower(item_name)')->orderBy('id')
            ->get(['id', 'cost_month_id', 'item_name', 'category_id'])
            ->map(fn (CostMonthLine $line): array => ['id' => $line->id, 'name' => $line->item_name, 'month' => MonthKey::format($line->month->month), 'category_id' => $line->category_id])
            ->all());
    }
}
