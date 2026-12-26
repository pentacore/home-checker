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
 */
final readonly class SpendingOfMonth
{
    /**
     * @param  list<PersonalExpense>  $own
     * @param  list<MemberEntry>  $shared  Every expense they paid or have a share of, also what someone else paid.
     * @param  list<MemberEntry>  $moves  Loans and repayments.
     * @param  array<int, PersonalDebt>  $cards  The person's cards that paid something shared, by the id of the entry.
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
    ) {}

    public static function nothing(): self
    {
        return new self([], [], [], 0, 0, 0, 0, 0, Spent::nothing(), []);
    }
}
