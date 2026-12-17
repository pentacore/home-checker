<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\CostItemVersion;
use App\Costs\SplitRule;
use App\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property CostItemVersion $resource
 */
final class CostItemVersionResource extends JsonResource
{
    /**
     * @return array{id: int, cost_item_id: int, amount: MoneyResource|null, split_rule: SplitRule, valid_from: string}
     */
    public function toArray(Request $request): array
    {
        $amount = $this->resource->amount;

        return [
            'id' => $this->resource->id,
            /** The cost item this version belongs to. */
            'cost_item_id' => $this->resource->cost_item_id,
            /** The cost in force from `valid_from` on, in the currency of the item; null for a utility item, whose amount comes from readings. */
            'amount' => $amount instanceof Money ? MoneyResource::make($amount) : null,
            /** How the cost is split: `income_share` by the members' incomes, `equal` half each. */
            'split_rule' => $this->resource->split_rule,
            /** The first day of the month this version starts in, `Y-m-d`. */
            'valid_from' => $this->resource->valid_from->toDateString(),
        ];
    }
}
