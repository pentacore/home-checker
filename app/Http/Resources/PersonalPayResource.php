<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Personal\PersonalPay;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a person is paid after tax from a month on.
 *
 * @property PersonalPay $resource
 */
final class PersonalPayResource extends JsonResource
{
    /**
     * @return array{id: string, amount: MoneyResource, from: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            /** The pay after tax each month. */
            'amount' => MoneyResource::make($this->resource->amount),
            /** The first month at this pay as `YYYY-MM`. */
            'from' => MonthKey::format($this->resource->valid_from),
        ];
    }
}
