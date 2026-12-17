<?php

declare(strict_types=1);

namespace App\Http\Resources\Statistics;

use App\Http\Resources\MoneyResource;
use App\Statistics\InterestSeries;
use App\Statistics\MonthRange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The mortgage's interest and amortisation month by month, from the bank's figures where there are any and the baseline projection otherwise.
 *
 * @phpstan-import-type Interest from InterestSeries
 *
 * @property array{range: MonthRange, interest: Interest} $resource
 */
final class InterestResource extends JsonResource
{
    use FormatsAmounts;

    /**
     * @return array{currency: string, from: string, to: string, parts: list<array{id: int, name: string}>, months: list<array{month: string, interest: MoneyResource, amortisation: MoneyResource, payment: MoneyResource, actual: bool, parts: list<array{part_id: int, interest: MoneyResource, amortisation: MoneyResource, actual: bool}>}>, totals: array{months: list<string>, actual_months: list<string>, interest: MoneyResource, amortisation: MoneyResource, payment: MoneyResource}}
     */
    public function toArray(Request $request): array
    {
        $range = $this->resource['range'];
        $interest = $this->resource['interest'];
        $currency = $interest['currency'];
        $totals = $interest['totals'];

        return [
            /** The base currency of the household, which every amount here is in. */
            'currency' => $currency,
            /** The first month of the range, `YYYY-MM`. */
            'from' => $range->fromKey(),
            /** The last month of the range, `YYYY-MM`; it may be in the future. */
            'to' => $range->toKey(),
            /** The loan parts of the mortgage; empty when the household has none. */
            'parts' => $interest['parts'],
            /** The months of the range that have a payment, the earliest first; a month in which every part is paid off or not yet open is not here. */
            'months' => array_map(fn (array $month): array => [
                'month' => $month['month'],
                /** The interest of every part added up. */
                'interest' => $this->money($month['interest'], $currency),
                /** The amortisation of every part added up, lump sums not included. */
                'amortisation' => $this->money($month['amortisation'], $currency),
                /** The interest plus the amortisation. */
                'payment' => $this->money($month['payment'], $currency),
                /** True when every part's figures are the bank's, false when at least one is projected. */
                'actual' => $month['actual'],
                /** The same per loan part, in the order of `parts`. */
                'parts' => array_map(fn (array $part): array => [
                    'part_id' => $part['part_id'],
                    'interest' => $this->money($part['interest'], $currency),
                    'amortisation' => $this->money($part['amortisation'], $currency),
                    /** True when this part's figures are what the bank reported for the month. */
                    'actual' => $part['actual'],
                ], $month['parts']),
            ], $interest['months']),
            /** The months of the answer added up. `months` lists the month keys they were built from and `actual_months` those that are the bank's. */
            'totals' => [
                'months' => $totals['months'],
                'actual_months' => $totals['actual_months'],
                'interest' => $this->money($totals['interest'], $currency),
                'amortisation' => $this->money($totals['amortisation'], $currency),
                'payment' => $this->money($totals['payment'], $currency),
            ],
        ];
    }
}
