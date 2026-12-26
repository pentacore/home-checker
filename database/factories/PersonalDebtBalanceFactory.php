<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Personal\Debts\PersonalDebt;
use App\Personal\Debts\PersonalDebtBalance;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PersonalDebtBalance>
 */
class PersonalDebtBalanceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * 20 000 before the payment of December 2026.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'personal_debt_id' => PersonalDebt::factory(),
            'month' => '2026-12-01',
            'balance_minor' => 2000000,
            'borrowed_minor' => 0,
        ];
    }
}
