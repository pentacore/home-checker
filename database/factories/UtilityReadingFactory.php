<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Costs\CostItem;
use App\Utilities\ElectricityInputs;
use App\Utilities\MeteredInputs;
use App\Utilities\UtilityCalculator;
use App\Utilities\UtilityKind;
use App\Utilities\UtilityReading;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UtilityReading>
 */
class UtilityReadingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * The inputs, the total and the currency follow the item, a utility item: give it with `for($item, 'item')`. The
     * total is what the calculator makes of the inputs, like a saved reading.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'cost_item_id' => CostItem::factory()->electricity(),
            'month' => '2026-08-01',
            'inputs' => fn (array $attributes): array => $this->inputs($this->item($attributes))->toArray(),
            'total_minor' => fn (array $attributes): int => $this->total($this->item($attributes), $attributes['inputs'] ?? null),
            'currency' => fn (array $attributes): string => $this->item($attributes)->currency,
        ];
    }

    /**
     * Sets the total in minor units; the inputs are left as they are.
     */
    public function totalling(int $minor): static
    {
        return $this->state(['total_minor' => $minor]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function item(array $attributes): CostItem
    {
        return CostItem::query()->whereKey($attributes['cost_item_id'])->firstOrFail();
    }

    private function inputs(CostItem $item): ElectricityInputs|MeteredInputs
    {
        return $item->utility_kind === UtilityKind::Metered
            ? new MeteredInputs(10960, '12.5')
            : new ElectricityInputs('50.25', '6.25', '3.5', '212.345', 21000);
    }

    private function total(CostItem $item, mixed $inputs): int
    {
        $inputs = is_array($inputs) ? $this->inputsFromArray($item, $inputs) : $this->inputs($item);

        return UtilityCalculator::total($item->utility_kind ?? UtilityKind::Electricity, $inputs, $item->currency)->minor;
    }

    /**
     * @param  array<string, mixed>  $inputs
     */
    private function inputsFromArray(CostItem $item, array $inputs): ElectricityInputs|MeteredInputs
    {
        return $item->utility_kind === UtilityKind::Metered ? MeteredInputs::fromArray($inputs) : ElectricityInputs::fromArray($inputs);
    }
}
