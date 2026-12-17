<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Ledger\LedgerEntry;
use App\Ledger\LedgerShare;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LedgerShare>
 */
class LedgerShareFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * The whole of the entry, held by a new member of the entry's household: give the entry with `for($entry, 'entry')`
     * and the holder with `heldBy($party)`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ledger_entry_id' => LedgerEntry::factory(),
            'party_type' => PartyType::Member,
            'party_id' => fn (array $attributes): int => User::factory()->create([
                'household_id' => LedgerEntry::query()->whereKey($attributes['ledger_entry_id'])->value('household_id'),
            ])->id,
            'amount_minor' => fn (array $attributes): int => (int) LedgerEntry::query()->whereKey($attributes['ledger_entry_id'])->value('total_minor'),
            'base_amount_minor' => fn (array $attributes): int => (int) $attributes['amount_minor'],
        ];
    }

    /**
     * Held by the given party, who must belong to the household of the entry.
     */
    public function heldBy(Party $party): static
    {
        return $this->state(fn (): array => [
            'party_type' => $party->type,
            'party_id' => $party->id,
        ]);
    }
}
