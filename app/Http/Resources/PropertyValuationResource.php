<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Mortgage\PropertyValuation;
use App\Mortgage\ValuationKind;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property PropertyValuation $resource
 */
final class PropertyValuationResource extends JsonResource
{
    /**
     * @return array{id: int, valued_on: string, amount: MoneyResource, kind: ValuationKind, counts_for_amortisation: bool, note: string|null}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            /** The day the value was set, `Y-m-d`. */
            'valued_on' => $this->resource->valued_on->toDateString(),
            /** The value, in the household's base currency. */
            'amount' => MoneyResource::make($this->resource->amount),
            /** `purchase`, `revaluation` or `estimate`. */
            'kind' => $this->resource->kind,
            /** Whether the amortisation requirement is measured against this valuation: true for a purchase and a revaluation, false for an estimate. */
            'counts_for_amortisation' => $this->resource->counts_for_amortisation(),
            'note' => $this->resource->note,
        ];
    }
}
