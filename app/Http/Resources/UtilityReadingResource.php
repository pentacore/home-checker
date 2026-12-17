<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Utilities\UtilityReading;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property UtilityReading $resource
 */
final class UtilityReadingResource extends JsonResource
{
    /**
     * @return array{id: int, cost_item_id: int, month: string, inputs: array{spot_ore: string, variable_ore: string, markup_ore: string, kwh: string, grid_fee_minor: int}|array{unit_price_minor: int, quantity: string}, total: MoneyResource}
     */
    public function toArray(Request $request): array
    {
        /** @var array{spot_ore: string, variable_ore: string, markup_ore: string, kwh: string, grid_fee_minor: int}|array{unit_price_minor: int, quantity: string} $inputs */
        $inputs = $this->resource->inputs;

        return [
            'id' => $this->resource->id,
            /** The utility cost item this reading belongs to. */
            'cost_item_id' => $this->resource->cost_item_id,
            /** The first day of the month the reading is for, `Y-m-d`. */
            'month' => $this->resource->month->toDateString(),
            /** The month's inputs as they were saved: prices and usage as decimal strings, fees in minor units; the shape follows the kind of the item. */
            'inputs' => $inputs,
            /** The total of the month, computed from the inputs when the reading was saved, in the currency of the item. */
            'total' => MoneyResource::make($this->resource->total),
        ];
    }
}
