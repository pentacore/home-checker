<?php

declare(strict_types=1);

namespace App\Http\Resources\Statistics;

use App\Http\Resources\MoneyResource;
use App\Statistics\YearOverYear;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A year against the year before it over the months closed in both.
 *
 * @phpstan-import-type Comparison from YearOverYear
 *
 * @property array{currency: string, comparison: Comparison} $resource
 */
final class YearOverYearResource extends JsonResource
{
    use FormatsAmounts;

    /**
     * @return array{year: int|null, previous_year: int|null, months_compared: int, months: list<array{month: string, previous_month: string, total: MoneyResource, previous_total: MoneyResource, difference: MoneyResource, change_percent: string|null}>, groups: list<array{name: string, total: MoneyResource, previous_total: MoneyResource, difference: MoneyResource, change_percent: string|null}>, totals: array{months: list<string>, previous_months: list<string>, total: MoneyResource, previous_total: MoneyResource, difference: MoneyResource, change_percent: string|null}}
     */
    public function toArray(Request $request): array
    {
        $currency = $this->resource['currency'];
        $comparison = $this->resource['comparison'];
        $totals = $comparison['totals'];

        return [
            /** The year compared; null when the household has no closed month. */
            'year' => $comparison['year'],
            /** The year it is compared with. */
            'previous_year' => $comparison['previous_year'],
            /** How many months were compared: those closed in both years. */
            'months_compared' => $comparison['months_compared'],
            /** The compared months, the earliest first: both years' totals and the difference. */
            'months' => array_map(fn (array $month): array => [
                /** The month of `year`, `YYYY-MM`. */
                'month' => $month['month'],
                /** The same calendar month of the year before, `YYYY-MM`. */
                'previous_month' => $month['previous_month'],
                'total' => $this->money($month['total'], $currency),
                'previous_total' => $this->money($month['previous_total'], $currency),
                'difference' => $this->money($month['difference'], $currency),
                /** The difference in percent of the previous total, two decimals as a string; null when that is 0. */
                'change_percent' => $month['change_percent'],
            ], $comparison['months']),
            /** Per group name as the lines froze it, summed over the compared months only, the largest first. */
            'groups' => array_map(fn (array $group): array => [
                'name' => $group['name'],
                'total' => $this->money($group['total'], $currency),
                'previous_total' => $this->money($group['previous_total'], $currency),
                'difference' => $this->money($group['difference'], $currency),
                'change_percent' => $group['change_percent'],
            ], $comparison['groups']),
            /** The compared months added up, with the month keys of both years they were built from. */
            'totals' => [
                'months' => $totals['months'],
                'previous_months' => $totals['previous_months'],
                'total' => $this->money($totals['total'], $currency),
                'previous_total' => $this->money($totals['previous_total'], $currency),
                'difference' => $this->money($totals['difference'], $currency),
                'change_percent' => $totals['change_percent'],
            ],
        ];
    }
}
