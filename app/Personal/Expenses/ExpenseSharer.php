<?php

declare(strict_types=1);

namespace App\Personal\Expenses;

use App\Costs\Exceptions\MonthIsClosed;
use App\Currency\RateUnavailable;
use App\Households\Household;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\Exceptions\InvalidLedgerEntry;
use App\Ledger\LedgerEntry;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Models\User;
use App\Personal\ClosedMonths;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\OwnerLock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Makes an own expense a shared one: it is deleted and becomes an entry of the ledger, both or neither.
 *
 * This is the one place where personal code writes something of the household. The rate is fetched first, and then the
 * household is locked before the owner, the order of everything that takes both. Until it is done the expense is private,
 * so whatever is refused, also by the rules of the ledger, is a refused personal change, which is not logged.
 *
 * @phpstan-import-type EntryInput from EntryRecorder
 */
final readonly class ExpenseSharer
{
    public function __construct(private EntryRecorder $recorder, private CardMarks $marks) {}

    /**
     * The entry is what is given and not what the expense says, but for a category that is not mentioned: that is the one of
     * the expense. A card that is not mentioned is that of the expense too, null is none. It becomes a mark on the entry, which
     * only the owner sees.
     *
     * @param  EntryInput  $entry
     * @param  array{card?: PersonalDebt|null}  $paidWith
     *
     * @throws ModelNotFoundException when the expense or the card is not that of the caller, or is gone by now
     * @throws PersonalChangeRefused when the entry is not an expense the owner paid or not valid, its rate cannot be had, or the card is not in use in its month
     * @throws MonthIsClosed when the month of the expense is closed, or that of the entry and there is a card to mark
     */
    public function share(PersonalExpense $expense, User $by, #[SensitiveParameter] array $entry, #[SensitiveParameter] array $paidWith = []): LedgerEntry
    {
        $household = $by->personalExpenses()->findOrFail($expense->id)->user->householdOrFail();
        throw_unless($entry['kind'] === EntryKind::Expense && $entry['payer']->equals(Party::of(PartyType::Member, $by->id)), PersonalChangeRefused::onlyOwnExpensesAreShared());

        try {
            $prepared = $this->recorder->prepare($household, $entry);

            return DB::transaction(function () use ($expense, $by, $household, $prepared, $paidWith): LedgerEntry {
                Household::lockBeforeMonths($household->id);
                $owner = OwnerLock::acquire(User::query()->whereKey($by->id));
                $current = $owner->personalExpenses()->with('card')->findOrFail($expense->id);
                $card = array_key_exists('card', $paidWith) ? $paidWith['card'] : $current->card;
                // The expense is taken out of its month, and a card also changes that of the entry.
                ClosedMonths::refuse($owner, $current->spent_on, ...($card instanceof PersonalDebt ? [$prepared->occurredOn] : []));
                $shared = $this->recorder->write($household, $owner, $prepared->withDefaultCategory($current->category_id));

                if ($card instanceof PersonalDebt) {
                    $this->marks->set($owner, $shared, $card);
                }

                $current->delete();

                return $shared;
            });
        } catch (RateUnavailable) {
            throw PersonalChangeRefused::expenseRateUnavailable();
        } catch (InvalidLedgerEntry $e) {
            throw PersonalChangeRefused::entryNotValid($e);
        }
    }
}
