<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthSplit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a month adds up to, in the base currency. Every figure can be explained by the lines of the month.
 *
 * @property MonthSplit $resource
 */
final class MonthTotalsResource extends JsonResource
{
    /**
     * @return array{total: MoneyResource, from_savings: MoneyResource, shared: MoneyResource, fixed_contributions: MoneyResource, payer_remainder: MoneyResource, pending_conversions: int}
     */
    public function toArray(Request $request): array
    {
        return [
            /** The full cost of the month: the sum of its lines. */
            'total' => MoneyResource::make($this->resource->total),
            /** The part of the cost paid from savings, which nobody splits. */
            'from_savings' => MoneyResource::make($this->resource->fromSavings),
            /** What is split: the total less the part from savings. */
            'shared' => MoneyResource::make($this->resource->shared),
            /** The sum of the fixed amounts by rule, whatever was transferred instead. They lower what everyone who shares pays, in proportion to their parts, and never by more than the shared amount. */
            'fixed_contributions' => MoneyResource::make($this->resource->fixedTotal),
            /** What the payer carries: the shared amount less every transfer. Below zero when the transfers come to more than the shared amount, which is a surplus. */
            'payer_remainder' => MoneyResource::make($this->resource->payerRemainder),
            /** How many lines still wait for their conversion to the base currency. Such a line counts zero in every figure here and in the transfers, so while this is above zero the figures are incomplete; 0 when every line is converted and for a month that is only planned. */
            'pending_conversions' => $this->resource->pendingConversions,
        ];
    }
}
