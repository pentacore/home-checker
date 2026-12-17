<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Households\Household;
use App\Mortgage\AmortisationRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AmortisationRule>
 */
class AmortisationRuleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * The two percent band above 70 % loan to value of the 2026 law. Give the household with `for($household)`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'household_id' => Household::factory(),
            'valid_from' => '2026-04-01',
            'ltv_over_percent' => '70.00',
            'required_percent' => '2.00',
            'source' => 'Lag (2026:226) 7 §',
        ];
    }
}
