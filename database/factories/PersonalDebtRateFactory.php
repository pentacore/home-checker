<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Personal\Debts\PersonalDebt;
use App\Personal\Debts\PersonalDebtRate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PersonalDebtRate>
 */
class PersonalDebtRateFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * 12 % from December 2026, without a fee.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'personal_debt_id' => PersonalDebt::factory(),
            'valid_from' => '2026-12-01',
            'percent' => '12.0000',
            'fee_minor' => 0,
        ];
    }
}
