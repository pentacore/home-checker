<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Mortgage\AmortisationRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property AmortisationRule $resource
 */
final class AmortisationRuleResource extends JsonResource
{
    /**
     * @return array{id: int, valid_from: string, ltv_over_percent: string, required_percent: string, source: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            /** The first day the rule applies, `Y-m-d`. */
            'valid_from' => $this->resource->valid_from->toDateString(),
            /** The edge of the band: the rule applies to a loan to value above it, a percent string with two decimals (`"70.00"`). `"0.00"` covers whatever no higher edge does. */
            'ltv_over_percent' => $this->resource->ltv_over_percent,
            /** The percent of the highest credit that must be amortised a year in this band, a percent string with two decimals. */
            'required_percent' => $this->resource->required_percent,
            /** Where the rule comes from. */
            'source' => $this->resource->source,
        ];
    }
}
