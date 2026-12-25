<?php

declare(strict_types=1);

namespace App\Http\Resources\Statistics;

use App\Http\Resources\MoneyResource;
use App\Money\Money;
use App\Statistics\MonthRange;
use App\Statistics\UtilityTrends;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Each utility's readings and closed-month amounts over a range.
 *
 * @phpstan-import-type Utilities from UtilityTrends
 *
 * @property array{currency: string, range: MonthRange|null, utilities: Utilities} $resource
 */
final class UtilitiesResource extends JsonResource
{
    use FormatsAmounts;

    /**
     * @return array{from: string|null, to: string|null, months: list<string>, items: list<array{item_id: int, name: string, group: string, kind: string, unit: string|null, currency: string, months: list<string>, readings: list<array{month: string, used_month: string, inputs: array<string, mixed>, total: MoneyResource}>, amounts: list<array{month: string, amount: MoneyResource}>, average_amount: MoneyResource|null, average_reading_total: MoneyResource|null}>}
     */
    public function toArray(Request $request): array
    {
        $currency = $this->resource['currency'];
        $range = $this->resource['range'];
        $utilities = $this->resource['utilities'];

        return [
            /** The first month of the range actually read, `YYYY-MM`; null when the household has no closed month. */
            'from' => $range?->fromKey(),
            /** The last month of the range actually read, `YYYY-MM`; null when the household has no closed month. */
            'to' => $range?->toKey(),
            /** The closed months that have a reading or a line of a utility. */
            'months' => $utilities['months'],
            /** The utility items that have a reading or a closed line in the range. */
            'items' => array_map(fn (array $item): array => [
                'item_id' => $item['item_id'],
                /** The name the item's latest closed line froze; its current name when it has none in the range. */
                'name' => $item['name'],
                'group' => $item['group'],
                /** `electricity` or `metered`. */
                'kind' => $item['kind'],
                /** The unit a metered utility is read in, such as `m³`; null for electricity. */
                'unit' => $item['unit'],
                /** The currency of the item and so of its readings; the amounts of the closed lines are in the base currency. */
                'currency' => $item['currency'],
                /** The months the item has a reading or a line in. */
                'months' => $item['months'],
                /** The month's reading as it was saved: the inputs (kWh, prices, quantity) and the total computed from them, in the item's currency. Only readings of closed months. `month` is the month the cost counts in; `used_month` the month the utility was used in, the one before when the cost is paid the month after it is used (`paid_month_after`), else the same. */
                'readings' => array_map(fn (array $reading): array => [
                    'month' => $reading['month'],
                    'used_month' => $reading['used_month'],
                    'inputs' => $reading['inputs'],
                    'total' => MoneyResource::make(Money::of($reading['total'], $item['currency'])),
                ], $item['readings']),
                /** What the closed month's line counted, in the base currency. */
                'amounts' => array_map(fn (array $point): array => ['month' => $point['month'], 'amount' => $this->money($point['amount'], $currency)], $item['amounts']),
                /** The average of the closed lines' amounts over the months that have one, rounded half up to a whole minor unit; null when there are none. */
                'average_amount' => $item['average_amount'] === null ? null : $this->money($item['average_amount'], $currency),
                /** The average of the readings' totals over the months that have one, in the item's currency; null when there are none. */
                'average_reading_total' => $item['average_reading_total'] === null ? null : MoneyResource::make(Money::of($item['average_reading_total'], $item['currency'])),
            ], $utilities['items']),
        ];
    }
}
