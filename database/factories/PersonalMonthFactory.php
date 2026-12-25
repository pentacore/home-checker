<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Costs\MonthStatus;
use App\Models\User;
use App\Personal\PersonalMonth;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PersonalMonth>
 */
class PersonalMonthFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * An open month without lines. Close it with `PersonalMonthEditor`, which freezes its figures.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'month' => '2026-08-01',
            'status' => MonthStatus::Open,
            'base_currency' => 'SEK',
        ];
    }
}
