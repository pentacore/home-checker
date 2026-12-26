<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\PersonalDebt;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DebtLoan>
 */
class DebtLoanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A loan without a balance or terms: every stored loan has one of each, so add them with their factories.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'personal_debt_id' => PersonalDebt::factory()->state(['kind' => DebtKind::Collected]),
            'name' => 'Lån A',
            'position' => 0,
            'came_with_move' => false,
            'is_new' => false,
        ];
    }
}
