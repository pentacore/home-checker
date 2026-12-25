<?php

declare(strict_types=1);

namespace App\Personal\Expenses;

use App\Costs\Exceptions\MonthIsClosed;
use App\Ledger\EntryKind;
use App\Ledger\LedgerEntry;
use App\Ledger\PartyType;
use App\Models\User;
use App\Personal\ClosedMonths;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\OwnerLock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * The only way to say which of a person's own cards paid an entry of the ledger. It is one transaction that first locks the
 * owner's row in `users`, and it writes nothing of the household: the entry, its history and what others are answered are the
 * same with a mark and without.
 */
final readonly class CardMarks
{
    /** What PostgreSQL answers when the row a key names is gone. */
    private const string FOREIGN_KEY_VIOLATION = '23503';

    /**
     * Marks an expense the owner paid with a card, in place of another one; null takes the mark away. One that changes nothing is
     * not refused in a closed month.
     *
     * @throws ModelNotFoundException when the owner is not the payer of such an expense in their household, or the card is not theirs
     * @throws PersonalChangeRefused when it is not a card in use in the month of the purchase
     * @throws MonthIsClosed when the owner has closed that month
     */
    public function set(User $owner, LedgerEntry $entry, #[SensitiveParameter] ?PersonalDebt $card): void
    {
        try {
            DB::transaction(function () use ($owner, $entry, $card): void {
                $current = OwnerLock::acquire(User::query()->whereKey($owner->id));
                // Read and not locked: it is the household's. Whoever changes it next leaves a mark that does not count.
                $paid = LedgerEntry::query()
                    ->where('household_id', $current->household_id)
                    ->where('kind', EntryKind::Expense)
                    ->where('payer_type', PartyType::Member)
                    ->where('payer_id', $current->id)
                    ->findOrFail($entry->id);
                $debt = $card instanceof PersonalDebt ? $current->personalDebts()->findOrFail($card->id) : null;
                $mark = $current->cardMarks()->firstWhere('ledger_entry_id', $paid->id);

                if ($mark?->personal_debt_id === $debt?->id) {
                    return;
                }

                ClosedMonths::refuse($current, $paid->occurred_on);

                if (! $debt instanceof PersonalDebt) {
                    $mark?->delete();

                    return;
                }

                throw_unless($debt->isCardInUseIn($paid->occurred_on), PersonalChangeRefused::cardNotInUse());
                $current->cardMarks()->updateOrCreate(['ledger_entry_id' => $paid->id], ['personal_debt_id' => $debt->id]);
            });
        } catch (QueryException $queryException) {
            // Someone deleted the entry after it was read.
            throw (string) $queryException->getCode() === self::FOREIGN_KEY_VIOLATION ? new ModelNotFoundException()->setModel(LedgerEntry::class, $entry->id) : $queryException;
        }
    }
}
