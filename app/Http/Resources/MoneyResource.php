<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An amount as an integer of minor units (öre, cent) and its ISO currency code. Never a float.
 *
 * @property Money $resource
 */
final class MoneyResource extends JsonResource
{
    /**
     * @return array{minor: int, currency: string}
     */
    public function toArray(Request $request): array
    {
        return [
            /** The amount in minor units; 123450 SEK is 1 234,50 kr. */
            'minor' => $this->resource->minor,
            /** The ISO 4217 currency code in capitals. */
            'currency' => $this->resource->currency,
        ];
    }
}
