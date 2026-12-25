<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use App\Personal\Expenses\PersonalExpense;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PersonalExpense>
 */
class PersonalExpenseFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * An expense of 100 kr in the base currency. The base amount follows the total, so give it and a rate too when the
     * currency is not the base currency.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'spent_on' => '2026-12-01',
            'description' => 'Bio',
            'total_minor' => 10000,
            'currency' => 'SEK',
            'rate' => null,
            'rate_date' => null,
            'rate_overridden' => false,
            'base_minor' => fn (array $attributes): int => (int) $attributes['total_minor'],
            'category_id' => null,
            'personal_debt_id' => null,
        ];
    }
}
