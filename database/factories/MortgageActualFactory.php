<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Mortgage\MortgageActual;
use App\Mortgage\MortgagePart;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MortgageActual>
 */
class MortgageActualFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * 5 900 kr of interest and 4 750 kr of amortisation in August 2026. Give the part with `for($part, 'part')`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'mortgage_part_id' => MortgagePart::factory(),
            'month' => '2026-08-01',
            'interest_minor' => 590000,
            'amortisation_minor' => 475000,
            'note' => null,
        ];
    }
}
