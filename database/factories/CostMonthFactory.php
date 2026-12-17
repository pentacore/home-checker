<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Costs\CostMonth;
use App\Costs\MonthStatus;
use App\Households\Household;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CostMonth>
 */
class CostMonthFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * An open December 2026 of the household. The payer and the partner are the household's: give it a payer and two
     * members first with `for($household)`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'household_id' => Household::factory(),
            'month' => '2026-12-01',
            'status' => MonthStatus::Open,
            'payer_id' => fn (array $attributes): int => (int) $this->household($attributes)->payer_id,
            'partner_id' => fn (array $attributes): int => (int) User::query()
                ->where('household_id', $attributes['household_id'])
                ->where('id', '!=', $this->household($attributes)->payer_id)
                ->orderBy('id')
                ->value('id'),
            'opened_at' => now(),
            'closed_at' => null,
            'closed_by' => null,
        ];
    }

    /**
     * A closed month, closed by its payer. The figures it froze are given with the attributes, if a test needs them.
     */
    public function closed(): static
    {
        return $this->state(fn (): array => [
            'status' => MonthStatus::Closed,
            'closed_at' => now(),
            'closed_by' => fn (array $resolved): mixed => $resolved['payer_id'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function household(array $attributes): Household
    {
        return Household::query()->whereKey($attributes['household_id'])->firstOrFail();
    }
}
