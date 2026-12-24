<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Costs\ContributionKind;
use App\Households\MemberContribution;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MemberContribution>
 */
class MemberContributionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A share from August 2026. A `fixed` kind needs `amount_minor` too.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'kind' => ContributionKind::Share,
            'amount_minor' => null,
            'currency' => 'SEK',
            'valid_from' => '2026-08-01',
        ];
    }
}
