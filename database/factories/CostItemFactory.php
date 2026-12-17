<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Utilities\UtilityKind;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CostItem>
 */
class CostItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * The group and the household must agree: `for($household)->for($group, 'group')`, or give neither and the group's household is used.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'cost_group_id' => CostGroup::factory(),
            'household_id' => fn (array $attributes): int => (int) CostGroup::query()->whereKey($attributes['cost_group_id'])->value('household_id'),
            'name' => 'Item '.fake()->unique()->numberBetween(1, 1_000_000),
            'currency' => 'SEK',
            'utility_kind' => null,
            'utility_unit' => null,
            'last_month' => null,
        ];
    }

    /**
     * An electricity utility item.
     */
    public function electricity(): static
    {
        return $this->state(['utility_kind' => UtilityKind::Electricity, 'utility_unit' => null]);
    }

    /**
     * A metered utility item such as water, read in the given unit.
     */
    public function metered(string $unit = 'm³'): static
    {
        return $this->state(['utility_kind' => UtilityKind::Metered, 'utility_unit' => $unit]);
    }
}
