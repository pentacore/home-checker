<?php

declare(strict_types=1);

namespace App\Http\Resources\Statistics;

use App\Http\Resources\MoneyResource;
use App\Statistics\ItemSeries;
use App\Statistics\MonthRange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Each item's amount month by month over a range.
 *
 * @phpstan-import-type Items from ItemSeries
 *
 * @property array{currency: string, range: MonthRange|null, items: Items} $resource
 */
final class ItemsResource extends JsonResource
{
    use FormatsAmounts;

    /**
     * @return array{from: string|null, to: string|null, months: list<string>, total_items: int, truncated: bool, items: list<array{name: string, group: string, months: list<string>, series: list<array{month: string, amount: MoneyResource}>, first_month: string, last_month: string, first_amount: MoneyResource, last_amount: MoneyResource, change: MoneyResource, change_percent: string|null, total: MoneyResource}>}
     */
    public function toArray(Request $request): array
    {
        $currency = $this->resource['currency'];
        $range = $this->resource['range'];
        $items = $this->resource['items']['items'];

        $months = array_values(array_unique(array_merge(...array_map(fn (array $item): array => $item['months'], $items))));
        sort($months);

        return [
            /** The first month of the range actually read, `YYYY-MM`; null when the household has no closed month. */
            'from' => $range?->fromKey(),
            /** The last month of the range actually read, `YYYY-MM`; null when the household has no closed month. */
            'to' => $range?->toKey(),
            /** The closed months the listed items have a line in. */
            'months' => $months,
            /** How many items the range holds before the cap of 500. */
            'total_items' => $this->resource['items']['total_items'],
            /** True when there are more items than the 500 listed: the smallest by total are left out. */
            'truncated' => $this->resource['items']['truncated'],
            /** The items by the item and group names the lines froze, the largest total first. One-off lines are items under their own name. */
            'items' => array_map(fn (array $item): array => [
                'name' => $item['name'],
                'group' => $item['group'],
                /** The months the item has a line in; the series is sparse, a month without a line is not made up. */
                'months' => $item['months'],
                /** The item's base amount in each of those months. */
                'series' => array_map(fn (array $point): array => ['month' => $point['month'], 'amount' => $this->money($point['amount'], $currency)], $item['series']),
                'first_month' => $item['first_month'],
                'last_month' => $item['last_month'],
                'first_amount' => $this->money($item['first_amount'], $currency),
                'last_amount' => $this->money($item['last_amount'], $currency),
                /** The last amount less the first. */
                'change' => $this->money($item['change'], $currency),
                /** The change in percent of the first amount, two decimals as a string; null when the first amount is 0. */
                'change_percent' => $item['change_percent'],
                /** The sum of the series. */
                'total' => $this->money($item['total'], $currency),
            ], $items),
        ];
    }
}
