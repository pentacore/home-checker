<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Households\Contact;
use App\Households\Household;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Contact>
 */
class ContactFactory extends Factory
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
            'name' => fake()->name(),
        ];
    }
}
