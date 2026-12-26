<?php

declare(strict_types=1);

namespace App\Personal\Expenses;

use App\Ledger\MemberEntry;
use App\Personal\Debts\PersonalDebt;
use SensitiveParameter;

/**
 * What a person wrote down for one month, and what the ledger says about them that month. The sums are in the household's
 * base currency.
 *
 * `expensesMinor` is what left their money: own expenses, and the whole of the shared ones they paid. What a card paid is not
 * in it but in `onCardMinor`, since it leaves with the bill. `upcomingMinor` is the part of `expensesMinor` whose day has not
 * come. `movesMinor` is what was lent and paid back, above zero for money in, and
 * `movesOutMinor` the part of it that went out. `alone` is the same of the own expenses, without anything of the ledger.
 *
 * `countsLedger` is false in a month opened before the ledger counted. `shared` and `moves` are then empty, and `uncounted` has the
 * shared expenses there are in the month all the same: they are in no sum, and only for the owner to be shown.
 */
final readonly class SpendingOfMonth
{
    /**
     * @param  list<PersonalExpense>  $own
     * @param  list<MemberEntry>  $shared  Every expense they paid or have a share of, also what someone else paid.
     * @param  list<MemberEntry>  $moves  Loans and repayments.
     * @param  array<int, PersonalDebt>  $cards  The person's cards that paid something shared, by the id of the entry, uncounted ones too.
     * @param  list<MemberEntry>  $uncounted
     */
    public function __construct(
        #[SensitiveParameter] public array $own,
        #[SensitiveParameter] public array $shared,
        #[SensitiveParameter] public array $moves,
        #[SensitiveParameter] public int $expensesMinor,
        #[SensitiveParameter] public int $movesMinor,
        #[SensitiveParameter] public int $movesOutMinor,
        #[SensitiveParameter] public int $upcomingMinor,
        #[SensitiveParameter] public int $onCardMinor,
        public Spent $alone,
        #[SensitiveParameter] public array $cards,
        public bool $countsLedger = true,
        #[SensitiveParameter] public array $uncounted = [],
    ) {}

    public static function nothing(): self
    {
        return new self([], [], [], 0, 0, 0, 0, 0, Spent::nothing(), []);
    }
}
