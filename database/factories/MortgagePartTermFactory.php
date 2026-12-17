<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MortgagePartTerm>
 */
class MortgagePartTermFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A rate of 3.05 % and 4 000 kr a month from August 2026. Give the part with `for($part, 'part')`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'mortgage_part_id' => MortgagePart::factory(),
            'valid_from' => '2026-08-01',
            'rate' => '3.0500',
            'monthly_amortisation_minor' => 400000,
        ];
    }
}
