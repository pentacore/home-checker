<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Money\Money;
use App\Mortgage\MortgageActual;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property MortgageActual $resource
 */
final class MortgageActualResource extends JsonResource
{
    /**
     * @return array{id: int, mortgage_part_id: int, month: string, interest: MoneyResource, amortisation: MoneyResource, payment: MoneyResource, note: string|null}
     */
    public function toArray(Request $request): array
    {
        $currency = $this->resource->part->currency();

        return [
            'id' => $this->resource->id,
            /** The loan part the bank reported for. */
            'mortgage_part_id' => $this->resource->mortgage_part_id,
            /** The month the figures are for, `YYYY-MM`. */
            'month' => $this->resource->month->format('Y-m'),
            /** The interest the bank charged for the month, in the household's base currency. */
            'interest' => MoneyResource::make(Money::of($this->resource->interest_minor, $currency)),
            /** The amount amortised in the month, in the household's base currency. */
            'amortisation' => MoneyResource::make(Money::of($this->resource->amortisation_minor, $currency)),
            /** The interest plus the amortisation: what the part cost in the month. */
            'payment' => MoneyResource::make(Money::of($this->resource->paymentMinor(), $currency)),
            /** A free note; null when there is none. */
            'note' => $this->resource->note,
        ];
    }
}
