<?php

declare(strict_types=1);

namespace Database\Factories\Categories;

use App\Categories\Category;
use App\Households\Household;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Category>
 */
class CategoryFactory extends Factory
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
            'name' => 'Category '.fake()->unique()->numberBetween(1, 1_000_000),
            'key' => null,
            'sort_order' => 0,
            'removed_at' => null,
        ];
    }

    /**
     * One that can no longer be chosen.
     */
    public function removed(): static
    {
        return $this->state(fn (): array => ['removed_at' => now()]);
    }
}
