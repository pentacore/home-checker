<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Personal\Debts\OlderBalance;
use App\Personal\Debts\PersonalDebt;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OlderBalance>
 */
class OlderBalanceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * 25 000 in June 2026, before the month the balance of `PersonalDebtBalanceFactory` is in.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'personal_debt_id' => PersonalDebt::factory(),
            'month' => '2026-06-01',
            'balance_minor' => 2500000,
        ];
    }
}
