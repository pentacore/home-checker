<?php

declare(strict_types=1);

namespace App\Personal\Expenses;

use App\Ledger\MemberEntry;
use App\Models\User;
use App\Money\Money;
use App\Personal\PersonalMonths;
use App\Personal\SeenEntries;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use SensitiveParameter;

/**
 * What one person spent: their own expenses, and apart from them the expenses of the ledger they paid or have a share of. The
 * day is the order of both. Loans and repayments are not there, and neither is the ledger in a month opened before it counted.
 *
 * `ledger` is only for a reader who may not see all of the ledger: the person's shares of the entries that are left out of
 * `shared`, together. It is null for everyone else. Who is looking is for `SharedExpenses` to say.
 */
final readonly class ExpenseList
{
    /**
     * @param  CarbonImmutable|null  $month  null when it is what is still to come, in any month
     * @param  list<PersonalExpense>  $own  each with its card loaded
     * @param  list<SharedExpense>  $shared
     */
    private function __construct(
        public ?CarbonImmutable $month,
        #[SensitiveParameter] public string $baseCurrency,
        #[SensitiveParameter] public array $own,
        #[SensitiveParameter] public array $shared,
        #[SensitiveParameter] public ?Money $ledger,
    ) {}

    /**
     * The month a date is in.
     *
     * @param  SeenEntries|null  $seen  what the reader may see of the ledger; null for all of it
     */
    public static function in(User $owner, CarbonImmutable $month, ?SeenEntries $seen = null): self
    {
        $first = $month->startOfMonth();
        $spending = MonthSpending::for($owner, $first, $first)->in($first);
        $baseCurrency = $owner->householdOrFail()->base_currency;
        $isSeen = fn (MemberEntry $entry): bool => ! $seen instanceof SeenEntries || $seen->has($entry);
        $hidden = array_filter($spending->shared, fn (MemberEntry $entry): bool => ! $isSeen($entry));

        return new self(
            $first,
            $baseCurrency,
            self::withCards($spending->own),
            array_values(array_map(
                fn (MemberEntry $entry): SharedExpense => self::shared($entry, $spending, $baseCurrency, tellsTotal: $seen instanceof SeenEntries ? $seen->paid($entry) : $entry->paidByMember),
                array_filter($spending->shared, $isSeen),
            )),
            $seen instanceof SeenEntries ? Money::of(array_sum(array_map(fn (MemberEntry $entry): int => $entry->shareMinor, $hidden)), $baseCurrency) : null,
        );
    }

    /**
     * What is entered for a day after today, for the owner: none is more than a year ahead.
     */
    public static function coming(User $owner): self
    {
        $today = CarbonImmutable::today();
        $first = $today->startOfMonth();
        $baseCurrency = $owner->householdOrFail()->base_currency;
        $read = MonthSpending::for($owner, $first, $first->addMonths(PersonalMonths::COMING));
        [$own, $shared] = [[], []];

        foreach (range(0, PersonalMonths::COMING) as $offset) {
            $spending = $read->in($first->addMonths($offset));
            $own = [...$own, ...array_filter($spending->own, fn (PersonalExpense $expense): bool => $expense->spent_on > $today)];

            foreach (array_filter($spending->shared, fn (MemberEntry $entry): bool => $entry->occurredOn > $today) as $entry) {
                $shared[] = self::shared($entry, $spending, $baseCurrency, tellsTotal: $entry->paidByMember);
            }
        }

        return new self(null, $baseCurrency, self::withCards($own), $shared, null);
    }

    private static function shared(MemberEntry $entry, SpendingOfMonth $spending, #[SensitiveParameter] string $baseCurrency, bool $tellsTotal): SharedExpense
    {
        return new SharedExpense(
            $entry,
            Money::of($entry->shareMinor, $baseCurrency),
            $tellsTotal ? Money::of($entry->totalMinor, $baseCurrency) : null,
            $spending->cards[$entry->id] ?? null,
        );
    }

    /**
     * @param  array<int, PersonalExpense>  $expenses
     * @return list<PersonalExpense>
     */
    private static function withCards(#[SensitiveParameter] array $expenses): array
    {
        return array_values(new Collection($expenses)->load('card')->all());
    }
}
