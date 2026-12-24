<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Costs\ContributionKind;
use App\Households\Household;
use App\Households\MemberContribution;
use App\Households\MemberRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /** The month the contributions of the states below start in: before any month a test looks at. */
    private const string SINCE = '2000-01-01';

    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'household_id' => null,
            'locale' => 'sv',
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ];
    }

    /**
     * Place the user in a household, on a share of its costs since long ago unless another state says otherwise.
     */
    public function inHousehold(Household $household): static
    {
        return $this->state(fn (array $attributes): array => [
            'household_id' => $household->id,
        ])->afterCreating(function (User $user) use ($household): void {
            MemberContribution::withoutEvents(fn (): MemberContribution => $user->contributions()->firstOrCreate(
                ['valid_from' => self::SINCE],
                ['kind' => ContributionKind::Share, 'currency' => $household->base_currency],
            ));
        });
    }

    /**
     * A member who only sees what concerns them.
     */
    public function contributor(): static
    {
        return $this->state(fn (array $attributes): array => [
            'role' => MemberRole::Contributor,
        ]);
    }

    /**
     * A member who can no longer sign in, and so does not contribute.
     */
    public function deactivated(): static
    {
        return $this->notContributing()->state(fn (array $attributes): array => [
            'deactivated_at' => now(),
        ]);
    }

    /**
     * A member who does not contribute.
     */
    public function notContributing(): static
    {
        return $this->afterCreating(function (User $user): void {
            MemberContribution::withoutEvents(fn (): MemberContribution => $user->contributions()->updateOrCreate(
                ['valid_from' => self::SINCE],
                ['kind' => ContributionKind::None, 'currency' => $user->household->base_currency ?? 'SEK'],
            ));
        });
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes): array => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the model has two-factor authentication configured.
     */
    public function withTwoFactor(): static
    {
        return $this->state(fn (array $attributes): array => [
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
            'two_factor_confirmed_at' => now(),
        ]);
    }
}
