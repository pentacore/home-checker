<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Money\Money;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use App\Mortgage\RateType;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property MortgagePart $resource
 */
final class MortgagePartResource extends JsonResource
{
    /**
     * @return array{id: int, mortgage_id: int, name: string, opening_month: string, opening_balance: MoneyResource, rate_type: RateType, rate_binding_ends_on: string|null, sort_order: int, current_term: MortgagePartTermResource|null, terms: list<MortgagePartTermResource>}
     */
    public function toArray(Request $request): array
    {
        $part = $this->resource;
        $current = $part->termInForceIn(CarbonImmutable::now()->startOfMonth());

        return [
            'id' => $part->id,
            'mortgage_id' => $part->mortgage_id,
            /** The name of the loan part, unique in the mortgage. */
            'name' => $part->name,
            /** The first day of the month the part opens in, `Y-m-d`. */
            'opening_month' => $part->opening_month->toDateString(),
            /** The balance at the start of the opening month, in the household's base currency. */
            'opening_balance' => MoneyResource::make(Money::of($part->opening_balance_minor, $part->currency())),
            /** `fixed` for a rate bound until a date, `variable` for one the bank can change. */
            'rate_type' => $part->rate_type,
            /** The last day the rate is bound, `Y-m-d`; null for a variable part or an open binding. */
            'rate_binding_ends_on' => $part->rate_binding_ends_on?->toDateString(),
            /** Where the part is listed among the others, lowest first. */
            'sort_order' => $part->sort_order,
            /** The term in force this month; null while the first term starts later. */
            'current_term' => $current instanceof MortgagePartTerm ? MortgagePartTermResource::make($current) : null,
            /** Every term of the part, the one that starts latest first. */
            'terms' => array_values($part->terms->map(fn ($term): MortgagePartTermResource => MortgagePartTermResource::make($term))->all()),
        ];
    }
}
