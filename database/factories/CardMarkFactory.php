<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Ledger\LedgerEntry;
use App\Models\User;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Expenses\CardMark;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CardMark>
 */
class CardMarkFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A mark counts only when its owner is the payer of the entry, so give the owner and the entry.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'ledger_entry_id' => LedgerEntry::factory(),
            'personal_debt_id' => fn (array $attributes): string => PersonalDebt::factory()->create(['user_id' => $attributes['user_id'], 'kind' => DebtKind::Card])->id,
        ];
    }
}
