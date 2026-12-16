<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Households\MemberIncome;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property MemberIncome $resource
 */
final class MemberIncomeResource extends JsonResource
{
    /**
     * @return array{id: int, amount: MoneyResource, valid_from: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            /** The monthly income from `valid_from` on. */
            'amount' => MoneyResource::make($this->resource->amount),
            /** The first day this income is in force, `Y-m-d`. */
            'valid_from' => $this->resource->valid_from->toDateString(),
        ];
    }
}
