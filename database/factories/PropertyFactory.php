<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Households\Household;
use App\Mortgage\Property;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Property>
 */
class PropertyFactory extends Factory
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
            'name' => 'Villa Solsidan',
        ];
    }
}
