<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Costs\CostMonthLine;
use App\Costs\CostMonthLineShare;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CostMonthLineShare>
 */
class CostMonthLineShareFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * Half of the 100 kr a factory line counts.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'cost_month_line_id' => CostMonthLine::factory(),
            'user_id' => User::factory(),
            'ratio' => '0.5000000000',
            'part_minor' => 5000,
        ];
    }
}
