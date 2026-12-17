<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Audit\Audit;
use App\Audit\AuditChannel;
use App\Households\Household;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Audit>
 */
class AuditFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'household_id' => Household::factory(),
            'user_id' => null,
            'token_id' => null,
            'channel' => AuditChannel::Cli->value,
            'tool' => null,
            'call_id' => null,
            'event' => 'updated',
            'auditable_type' => 'household',
            'auditable_id' => 1,
            'old_values' => [],
            'new_values' => [],
        ];
    }
}
