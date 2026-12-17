<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePart;
use App\Mortgage\RateType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MortgagePart>
 */
class MortgagePartFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A variable part of 2 300 000 kr that opens in August 2026; it has no term until one is made for it. Give the mortgage
     * with `for($mortgage, 'mortgage')`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'mortgage_id' => Mortgage::factory(),
            'name' => fake()->unique()->words(2, true),
            'opening_month' => '2026-08-01',
            'opening_balance_minor' => 230000000,
            'rate_type' => RateType::Variable,
            'rate_binding_ends_on' => null,
            'sort_order' => 0,
        ];
    }

    /**
     * A part with a fixed rate that is bound until the date.
     */
    public function fixed(string $bindingEndsOn): static
    {
        return $this->state([
            'rate_type' => RateType::Fixed,
            'rate_binding_ends_on' => $bindingEndsOn,
        ]);
    }
}
