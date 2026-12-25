<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Debts\PersonalDebtPlan;
use App\Personal\PaymentInterval;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PersonalDebtPlan>
 */
class PersonalDebtPlanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * 1 000 every month from December 2026.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'personal_debt_id' => PersonalDebt::factory(),
            'valid_from' => '2026-12-01',
            'way' => PaymentWay::Same,
            'amount_minor' => 100000,
            'percent' => null,
            'interval' => PaymentInterval::Month,
            'due_from' => '2026-12-01',
            'purchases_minor' => 0,
        ];
    }
}
