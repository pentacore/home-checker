<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\DebtLoanBalance;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DebtLoanBalance>
 */
class DebtLoanBalanceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * 40 000 before the payment of January 2027.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'loan_id' => DebtLoan::factory(),
            'month' => '2027-01-01',
            'balance_minor' => 4000000,
            'borrowed_minor' => 0,
        ];
    }
}
