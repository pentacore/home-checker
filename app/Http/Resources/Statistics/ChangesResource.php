<?php

declare(strict_types=1);

namespace App\Http\Resources\Statistics;

use App\Http\Resources\MoneyResource;
use App\Statistics\ChangesSince;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What changed between a closed month and the latest closed month.
 *
 * @phpstan-import-type Changes from ChangesSince
 *
 * @property array{currency: string, changes: Changes} $resource
 */
final class ChangesResource extends JsonResource
{
    use FormatsAmounts;

    /**
     * @return array{since: string, latest: string|null, rows: list<array{name: string, group: string, before: MoneyResource, after: MoneyResource, change: MoneyResource, change_percent: string|null, status: 'increased'|'decreased'|'new'|'ended'|'unchanged', rate_only: bool, months: list<string>}>, total_before: MoneyResource, total_after: MoneyResource, total_change: MoneyResource}
     */
    public function toArray(Request $request): array
    {
        $currency = $this->resource['currency'];
        $changes = $this->resource['changes'];

        return [
            /** The month compared from, `YYYY-MM`. */
            'since' => $changes['since'],
            /** The latest closed month, which `since` is compared with, `YYYY-MM`. */
            'latest' => $changes['latest'],
            /** Each item by the item and group names the lines froze, the largest change first. */
            'rows' => array_map(fn (array $row): array => [
                'name' => $row['name'],
                'group' => $row['group'],
                /** The item's base amount in `since`; 0 for a `new` item. */
                'before' => $this->money($row['before'], $currency),
                /** The item's base amount in the latest closed month; 0 for an `ended` item. */
                'after' => $this->money($row['after'], $currency),
                /** `after` less `before`. */
                'change' => $this->money($row['change'], $currency),
                /** The change in percent of `before`, two decimals as a string; null when `before` is 0. */
                'change_percent' => $row['change_percent'],
                /** `new` is only in the latest month, `ended` only in `since`; the others are in both and rose, fell or stayed. */
                'status' => $row['status']->value,
                /** True when the amount in the item's own currency is the same in both months and only the exchange rate moved the base amount. */
                'rate_only' => $row['rate_only'],
                /** The two months the row was built from: `since` and the latest closed month. */
                'months' => $row['months'],
            ], $changes['rows']),
            /** The base amount of every item in `since`. */
            'total_before' => $this->money($changes['total_before'], $currency),
            /** The base amount of every item in the latest closed month. */
            'total_after' => $this->money($changes['total_after'], $currency),
            /** The total change: the sum of the rows' changes. */
            'total_change' => $this->money($changes['total_change'], $currency),
        ];
    }
}
