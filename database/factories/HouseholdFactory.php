<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Households\Household;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Household>
 */
class HouseholdFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Household',
            'base_currency' => 'SEK',
            'payer_id' => null,
            'transfer_rounding_minor' => 10000,
        ];
    }
}
