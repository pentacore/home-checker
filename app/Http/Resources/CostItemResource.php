<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\CostItem;
use App\Utilities\UtilityKind;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property CostItem $resource
 */
final class CostItemResource extends JsonResource
{
    /**
     * @return array{id: int, name: string, cost_group_id: int, category_id: int|null, currency: string, utility_kind: UtilityKind|null, utility_unit: string|null, paid_month_after: bool, last_month: string|null, mortgage_id: int|null, versions?: AnonymousResourceCollection}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            /** The group the cost is listed under. */
            'cost_group_id' => $this->resource->cost_group_id,
            /** The category the cost goes to, in every month; null when it has none. It may be one that is removed. */
            'category_id' => $this->resource->category_id,
            /** The ISO 4217 currency code the cost is paid in. */
            'currency' => $this->resource->currency,
            /** `electricity` or `metered` for a utility whose amount follows readings, null for a fixed cost. */
            'utility_kind' => $this->resource->utility_kind,
            /** The unit of a metered utility, for example `m³`; null for any other cost. */
            'utility_unit' => $this->resource->utility_unit,
            /** Whether the utility is paid the month after it is used, so that what counts in December was used in November; always false for a cost that is not a utility. It changes which month the use is shown in, never an amount. */
            'paid_month_after' => $this->resource->paid_month_after,
            /** The first day of the last month the cost makes a line in, `Y-m-d`; null while it has no end. */
            'last_month' => $this->resource->last_month?->toDateString(),
            /** The id of the mortgage the cost is the Loan line of, so that its planned amount follows the mortgage's payment; null for any other cost. */
            'mortgage_id' => $this->resource->mortgage_id,
            /** The versions of the cost, the one in force from the latest `valid_from` first; only in the answer to creating the cost, which holds its first version. */
            'versions' => CostItemVersionResource::collection($this->whenLoaded('versions')),
        ];
    }
}
