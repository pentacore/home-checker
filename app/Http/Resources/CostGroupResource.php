<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\CostGroup;
use App\Costs\SplitRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property CostGroup $resource
 */
final class CostGroupResource extends JsonResource
{
    /**
     * @return array{id: int, name: string, sort_order: int, default_split_rule: SplitRule}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            /** Where the group comes in the list, lowest first. */
            'sort_order' => $this->resource->sort_order,
            /** How the costs in this group are split by default. */
            'default_split_rule' => $this->resource->default_split_rule,
        ];
    }
}
