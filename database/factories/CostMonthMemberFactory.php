<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Costs\ContributionKind;
use App\Costs\CostMonth;
use App\Costs\CostMonthMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CostMonthMember>
 */
class CostMonthMemberFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A share with nothing frozen or said about the transfer. A `fixed` kind needs `fixed_minor` too.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'cost_month_id' => CostMonth::factory(),
            'user_id' => User::factory(),
            'kind' => ContributionKind::Share,
            'fixed_minor' => null,
            'calculated_minor' => null,
            'override_minor' => null,
            'override_reason' => null,
            'received_at' => null,
        ];
    }
}
