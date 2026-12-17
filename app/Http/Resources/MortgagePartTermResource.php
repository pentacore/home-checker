<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Money\Money;
use App\Mortgage\MortgagePartTerm;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property MortgagePartTerm $resource
 */
final class MortgagePartTermResource extends JsonResource
{
    /**
     * @return array{id: int, mortgage_part_id: int, valid_from: string, rate: string, monthly_amortisation: MoneyResource}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            /** The part this term belongs to. */
            'mortgage_part_id' => $this->resource->mortgage_part_id,
            /** The first day of the month the term starts in, `Y-m-d`. */
            'valid_from' => $this->resource->valid_from->toDateString(),
            /** The interest rate as a percent string with four decimals, for example `"3.0500"`. */
            'rate' => $this->resource->rate,
            /** The amortisation of each month, in the household's base currency. */
            'monthly_amortisation' => MoneyResource::make(Money::of($this->resource->monthly_amortisation_minor, $this->resource->part->currency())),
        ];
    }
}
