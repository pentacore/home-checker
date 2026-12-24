<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\ContributionKind;
use App\Households\MemberContribution;
use App\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property MemberContribution $resource
 */
final class MemberContributionResource extends JsonResource
{
    /**
     * @return array{id: int, kind: ContributionKind, amount: MoneyResource|null, valid_from: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            /** `share` takes part in the split of every shared cost, `fixed` pays `amount` a month and `none` does not contribute. */
            'kind' => $this->resource->kind,
            /** The amount a month of a `fixed` contribution, in the household's base currency; null for the other kinds. */
            'amount' => $this->resource->amount_minor === null ? null : MoneyResource::make(Money::of($this->resource->amount_minor, $this->resource->currency)),
            /** The first day this contribution is in force, `Y-m-d`, always the first of a month. `1000-01-01` means from the start. */
            'valid_from' => $this->resource->valid_from->toDateString(),
        ];
    }
}
