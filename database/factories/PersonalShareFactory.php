<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use App\Personal\PersonalShare;
use App\Personal\ShareLevel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PersonalShare>
 */
class PersonalShareFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * Picked payments, between two people without a household: it gives nothing until both are in the same one.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'owner_id' => User::factory(),
            'recipient_id' => User::factory(),
            'level' => ShareLevel::Picked,
        ];
    }
}
