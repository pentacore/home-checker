<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\PersonalDebt;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PersonalDebt>
 */
class PersonalDebtFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A loan without a balance, rate or plan: every stored debt has one of each, so add them with their factories.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => 'Privatlån',
            'kind' => DebtKind::Loan,
            'currency' => 'SEK',
            'comment' => null,
            'shared' => false,
            'ended_from' => null,
            'is_new' => false,
        ];
    }
}
