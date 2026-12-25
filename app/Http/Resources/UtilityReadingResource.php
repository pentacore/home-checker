<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Utilities\ElectricityInputs;
use App\Utilities\UtilityCalculator;
use App\Utilities\UtilityReading;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property UtilityReading $resource
 */
final class UtilityReadingResource extends JsonResource
{
    /**
     * @return array{id: int, cost_item_id: int, month: string, used_month: string, inputs: array{spot_ore: string, variable_ore: string, markup_ore: string, kwh: string, grid_fee_minor: int}|array{unit_price_minor: int, quantity: string}, total: MoneyResource, electricity_total: MoneyResource|null, paid_ore_per_kwh: string|null}
     */
    public function toArray(Request $request): array
    {
        /** @var array{spot_ore: string, variable_ore: string, markup_ore: string, kwh: string, grid_fee_minor: int}|array{unit_price_minor: int, quantity: string} $inputs */
        $inputs = $this->resource->inputs;
        $electricity = isset($inputs['kwh']) ? ElectricityInputs::fromArray($inputs) : null;
        $total = $this->resource->total;

        return [
            'id' => $this->resource->id,
            /** The utility cost item this reading belongs to. */
            'cost_item_id' => $this->resource->cost_item_id,
            /** The first day of the month the cost of the reading counts in, `Y-m-d`: the `{month}` it was saved under. */
            'month' => $this->resource->month->toDateString(),
            /** The first day of the month the utility was used in, `Y-m-d`: the month before `month` when the cost is paid the month after it is used (`paid_month_after`), else the same as `month`. */
            'used_month' => $this->resource->usedMonth()->toDateString(),
            /** The month's inputs as they were saved: prices and usage as decimal strings, fees in minor units; the shape follows the kind of the item. */
            'inputs' => $inputs,
            /** The total of the month, computed from the inputs when the reading was saved, in the currency of the item. */
            'total' => MoneyResource::make($total),
            /** What the electricity itself cost, VAT included: the total without the grid fee. Null for a metered supply. */
            'electricity_total' => $electricity instanceof ElectricityInputs ? MoneyResource::make(UtilityCalculator::electricityPart($electricity, $total)) : null,
            /** What a kWh really cost in öre, VAT and grid fee included: the total over the kWh used, a decimal string with two decimals. Null for a metered supply and when nothing was used. */
            'paid_ore_per_kwh' => $electricity instanceof ElectricityInputs ? UtilityCalculator::paidOrePerKwh($electricity, $total) : null,
        ];
    }
}
