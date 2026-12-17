<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Households\Household;
use App\Ledger\EntryKind;
use App\Ledger\LedgerEntry;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LedgerEntry>
 */
class LedgerEntryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * An expense of 100 kr in the base currency, paid by a new member of the household, with no shares: this writes the
     * rows directly, so add shares with `LedgerShareFactory` or record the entry through `EntryRecorder` instead. The
     * base total follows the total, so give it too when the currency is not the base currency.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'household_id' => Household::factory(),
            'kind' => EntryKind::Expense,
            'occurred_on' => '2026-12-01',
            'description' => 'Entry '.fake()->unique()->numberBetween(1, 1_000_000),
            'payer_type' => PartyType::Member,
            'payer_id' => fn (array $attributes): int => User::factory()->create(['household_id' => $attributes['household_id']])->id,
            'currency' => 'SEK',
            'total_minor' => 10000,
            'rate' => null,
            'rate_date' => null,
            'rate_overridden' => false,
            'base_total_minor' => fn (array $attributes): int => (int) $attributes['total_minor'],
            'created_by' => null,
        ];
    }

    /**
     * Paid by the given party, who must belong to the household.
     */
    public function paidBy(Party $payer): static
    {
        return $this->state(fn (): array => [
            'payer_type' => $payer->type,
            'payer_id' => $payer->id,
        ]);
    }
}
