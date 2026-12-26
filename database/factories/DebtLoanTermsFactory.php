<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\DebtLoanTerms;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DebtLoanTerms>
 */
class DebtLoanTermsFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * 14 % from January 2027 with a minimum of 900.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'loan_id' => DebtLoan::factory(),
            'valid_from' => '2027-01-01',
            'percent' => '14.0000',
            'minimum_minor' => 90000,
        ];
    }
}
