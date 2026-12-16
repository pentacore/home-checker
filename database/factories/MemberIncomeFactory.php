<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MemberIncome>
 */
class MemberIncomeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * Set `amount` to change the income: it writes `amount_minor` and `currency` together.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'amount' => Money::of(3800000, 'SEK'),
            'valid_from' => '2026-08-01',
        ];
    }
}
