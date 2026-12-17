<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Mortgage\Mortgage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Mortgage $resource
 */
final class MortgageResource extends JsonResource
{
    /**
     * @return array{id: int, name: string, exempt_from_requirement: bool, note: string|null, currency: string, parts: list<MortgagePartResource>}
     */
    public function toArray(Request $request): array
    {
        $mortgage = $this->resource;

        return [
            'id' => $mortgage->id,
            /** The name of the mortgage. */
            'name' => $mortgage->name,
            /** Whether the loan is exempt from the amortisation requirement, which hides the requirement. */
            'exempt_from_requirement' => $mortgage->exempt_from_requirement,
            'note' => $mortgage->note,
            /** The currency of every amount of the mortgage: the household's base currency. */
            'currency' => $mortgage->household->base_currency,
            /** The loan parts in the order they are listed, each with the term in force this month and its term history. */
            'parts' => array_values($mortgage->parts->map(fn ($part): MortgagePartResource => MortgagePartResource::make($part))->all()),
        ];
    }
}
