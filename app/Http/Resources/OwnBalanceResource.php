<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What the caller and one other person owe each other, netted.
 *
 * @property array{name: string, amount: Money} $resource
 */
final class OwnBalanceResource extends JsonResource
{
    /**
     * @return array{name: string, amount: MoneyResource}
     */
    public function toArray(Request $request): array
    {
        return [
            /** The other person. */
            'name' => $this->resource['name'],
            /** In the base currency: above zero when the other owes the caller, below zero when the caller owes them. */
            'amount' => MoneyResource::make($this->resource['amount']),
        ];
    }
}
