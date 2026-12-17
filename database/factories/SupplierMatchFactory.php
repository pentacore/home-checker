<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Costs\CostItem;
use App\Invoices\SupplierMatch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupplierMatch>
 */
class SupplierMatchFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * The item decides the household: give the household with `for($household)` and an item of it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'cost_item_id' => CostItem::factory(),
            'household_id' => fn (array $attributes): int => (int) CostItem::query()->whereKey($attributes['cost_item_id'])->value('household_id'),
            'supplier_key' => 'supplier '.fake()->unique()->numberBetween(1, 1_000_000),
        ];
    }
}
