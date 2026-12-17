<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Costs\CostGroup;
use App\Costs\SplitRule;
use App\Households\Household;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CostGroup>
 */
class CostGroupFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'household_id' => Household::factory(),
            'name' => 'Group '.fake()->unique()->numberBetween(1, 1_000_000),
            'sort_order' => 0,
            'default_split_rule' => SplitRule::IncomeShare,
        ];
    }
}
