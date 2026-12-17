<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Mortgage\Mortgage;
use App\Mortgage\MortgageScenario;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MortgageScenario>
 */
class MortgageScenarioFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A scenario without assumptions. A mortgage already has its baseline, so this makes another one. Give the mortgage
     * with `for($mortgage, 'mortgage')`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'mortgage_id' => Mortgage::factory(),
            'name' => fake()->unique()->words(3, true),
            'is_baseline' => false,
            'assumptions' => [],
            'note' => null,
        ];
    }

    /**
     * A scenario with these assumptions, as their stored arrays.
     *
     * @param  list<array<string, int|string|null>>  $assumptions
     */
    public function withAssumptions(array $assumptions): static
    {
        return $this->state(['assumptions' => $assumptions]);
    }
}
