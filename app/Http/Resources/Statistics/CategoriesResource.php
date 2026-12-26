<?php

declare(strict_types=1);

namespace App\Http\Resources\Statistics;

use App\Http\Resources\MoneyResource;
use App\Statistics\CategorySeries;
use App\Statistics\MonthRange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Where the household's money went, by category, month by month.
 *
 * @property array{currency: string, range: MonthRange, series: CategorySeries} $resource
 */
final class CategoriesResource extends JsonResource
{
    use FormatsAmounts;

    /**
     * @return array{currency: string, from: string, to: string, months: list<array{month: string, closed: bool, total: MoneyResource, from_savings: MoneyResource, incomplete: bool, rows: list<array{category_id: int|null, amount: MoneyResource}>}>}
     */
    public function toArray(Request $request): array
    {
        $range = $this->resource['range'];
        $currency = $this->resource['currency'];

        return [
            /** The base currency of the household, which every amount here is in. */
            'currency' => $currency,
            /** The first month of the range, `YYYY-MM`. */
            'from' => $range->fromKey(),
            /** The last month of the range, `YYYY-MM`. */
            'to' => $range->toKey(),
            /** The months of the range that the household has opened, the earliest first. One that was never opened is not here. */
            'months' => array_map(fn (array $month): array => [
                'month' => $month['month'],
                /** Whether the month is closed. An open one can still change. */
                'closed' => $month['closed'],
                /** What the rows come to. */
                'total' => $this->money($month['total'], $currency),
                /** The part of the costs that was paid from savings. It is in `total` and in the rows. */
                'from_savings' => $this->money($month['from_savings'], $currency),
                /** Whether a cost has no figure yet, because a reading or an exchange rate is missing, and counts as zero: say so beside the total, and never compare the month with another. */
                'incomplete' => $month['incomplete'],
                /** The largest first, and what has no category last, with `category_id` null. */
                'rows' => array_map(fn (array $row): array => [
                    'category_id' => $row['category_id'],
                    'amount' => $this->money($row['amount'], $currency),
                ], $month['rows']),
            ], $this->resource['series']->months),
        ];
    }
}
