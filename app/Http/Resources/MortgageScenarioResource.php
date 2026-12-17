<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Mortgage\Assumption;
use App\Mortgage\MortgageScenario;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property MortgageScenario $resource
 */
final class MortgageScenarioResource extends JsonResource
{
    /**
     * @return array{id: int, name: string, is_baseline: bool, note: string|null, assumptions: list<array<string, int|string|null>>}
     */
    public function toArray(Request $request): array
    {
        $scenario = $this->resource;

        return [
            'id' => $scenario->id,
            /** The name of the scenario, unique in the mortgage. */
            'name' => $scenario->name,
            /** Whether this is the mortgage's baseline: the scenario the forecast follows, which is never deleted. */
            'is_baseline' => $scenario->is_baseline,
            'note' => $scenario->note,
            /** The what-ifs of the scenario in the shapes the API takes: dates are the first day of a month, rates percent strings with four decimals, amounts minor units of the household's base currency. */
            'assumptions' => array_map(fn (Assumption $assumption): array => $assumption->toArray(), $scenario->assumptionList()),
        ];
    }
}
