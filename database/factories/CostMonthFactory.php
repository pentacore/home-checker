<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Costs\ContributionKind;
use App\Costs\CostMonth;
use App\Costs\CostMonthMember;
use App\Costs\MonthStatus;
use App\Households\Household;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use LogicException;

/**
 * @extends Factory<CostMonth>
 */
class CostMonthFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * An open December 2026 of the household. The payer is the household's, and its first other member takes part on a
     * share: give it a payer and two members first with `for($household)`. A household with one member has a month
     * without anyone else in it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'household_id' => Household::factory(),
            'month' => '2026-12-01',
            'status' => MonthStatus::Open,
            'payer_id' => fn (array $attributes): int => (int) $this->household($attributes)->payer_id,
            'opened_at' => now(),
            'closed_at' => null,
            'closed_by' => null,
        ];
    }

    /**
     * The month with its participants, stored without a trace in the audit trail like the rest of a test's arrangement.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (CostMonth $month): void {
            $other = $this->otherMember($month);

            if ($other instanceof User) {
                $this->take($month, $other, []);
            }
        });
    }

    /**
     * What the month says about one person besides the payer (`calculated_minor`, `override_minor`, `kind` and so on);
     * the household's first other member unless `$user` is given, who then takes part as well.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function participant(array $attributes = [], ?User $user = null): static
    {
        return $this->afterCreating(function (CostMonth $month) use ($attributes, $user): void {
            $this->take($month, $user ?? $this->otherMember($month) ?? throw new LogicException('The household has no member besides the payer.'), $attributes);
        });
    }

    /**
     * A closed month, closed by its payer. The figures it froze are given with the attributes, `participant()` and
     * the lines' `frozen()`, if a test needs them.
     */
    public function closed(): static
    {
        return $this->state(fn (): array => [
            'status' => MonthStatus::Closed,
            'closed_at' => now(),
            'closed_by' => fn (array $resolved): mixed => $resolved['payer_id'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function household(array $attributes): Household
    {
        return Household::query()->whereKey($attributes['household_id'])->firstOrFail();
    }

    private function otherMember(CostMonth $month): ?User
    {
        return User::query()->where('household_id', $month->household_id)->whereKeyNot($month->payer_id)->orderBy('id')->first();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function take(CostMonth $month, User $user, array $attributes): void
    {
        $member = CostMonthMember::query()->firstOrNew(['cost_month_id' => $month->id, 'user_id' => $user->id], ['kind' => ContributionKind::Share]);
        $member->fill($attributes)->saveQuietly();
    }
}
