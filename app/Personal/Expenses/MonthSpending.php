<?php

declare(strict_types=1);

namespace App\Personal\Expenses;

use App\Ledger\EntryKind;
use App\Ledger\MemberEntries;
use App\Ledger\MemberEntry;
use App\Models\User;
use App\Personal\PersonalMonth;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * What one person spent in any number of months: their own expenses and the ledger, as both were stored when `for()` read them.
 * The queries are the same few however many months, expenses and entries there are. Nothing is written, locked or fetched.
 *
 * A month opened before the ledger counted (`PersonalMonth::$counts_ledger`) has nothing of the ledger: a dinner or a
 * repayment may have been entered there as a line. A month that is not stored has it.
 */
final readonly class MonthSpending
{
    /**
     * @param  array<string, list<PersonalExpense>>  $expenses  by month (`Y-m`)
     * @param  array<string, list<MemberEntry>>  $entries  by month (`Y-m`)
     * @param  array<int, true>  $onCard  by the id of the entries one of the person's cards paid
     * @param  array<string, true>  $withoutLedger  by month (`Y-m`)
     */
    private function __construct(
        private CarbonImmutable $from,
        private CarbonImmutable $to,
        private CarbonImmutable $today,
        #[SensitiveParameter] private array $expenses,
        #[SensitiveParameter] private array $entries,
        #[SensitiveParameter] private array $onCard,
        #[SensitiveParameter] private array $withoutLedger,
    ) {}

    /**
     * Reads the months from the one a date is in to that of another.
     */
    public static function for(User $owner, CarbonImmutable $from, CarbonImmutable $to): self
    {
        [$first, $last] = [$from->startOfMonth(), $to->endOfMonth()];
        $days = [$first->toDateString(), $last->toDateString()];
        $marks = $owner->cardMarks()
            ->whereHas('entry', fn (Builder $entries): Builder => $entries->whereBetween('occurred_on', $days))
            ->with(['entry', 'card.rates'])
            ->get();
        $expenses = [];
        $entries = [];

        foreach ($owner->personalExpenses()->whereBetween('spent_on', $days)->oldest('spent_on')->orderBy('id')->get() as $expense) {
            $expenses[$expense->spent_on->format('Y-m')][] = $expense;
        }

        foreach (MemberEntries::of($owner, $first, $last) as $entry) {
            $entries[$entry->occurredOn->format('Y-m')][] = $entry;
        }

        return new self(
            $first,
            $last,
            CarbonImmutable::today(),
            $expenses,
            $entries,
            array_fill_keys($marks->filter(fn (CardMark $mark): bool => $mark->counts())->map(fn (CardMark $mark): int => $mark->ledger_entry_id)->all(), true),
            array_fill_keys($owner->personalMonths()->where('counts_ledger', false)->whereBetween('month', $days)->get()
                ->map(fn (PersonalMonth $month): string => $month->month->format('Y-m'))->all(), true),
        );
    }

    /**
     * The month a date is in.
     *
     * @throws InvalidArgumentException when it is not one of those that were read
     */
    public function in(CarbonImmutable $month): SpendingOfMonth
    {
        throw_if($month < $this->from || $month > $this->to, InvalidArgumentException::class, 'The month was not read.');

        $key = $month->format('Y-m');
        $entries = isset($this->withoutLedger[$key]) ? [] : $this->entries[$key] ?? [];
        $own = $this->expenses[$key] ?? [];
        $shared = array_values(array_filter($entries, fn (MemberEntry $entry): bool => $entry->kind === EntryKind::Expense));
        $moves = array_values(array_filter($entries, fn (MemberEntry $entry): bool => $entry->kind !== EntryKind::Expense));
        $expensesMinor = 0;
        $upcomingMinor = 0;
        $onCardMinor = 0;

        $paid = [
            ...array_map(fn (PersonalExpense $expense): array => [$expense->spent_on, $expense->base_minor, $expense->personal_debt_id !== null], $own),
            ...array_map(fn (MemberEntry $entry): array => [$entry->occurredOn, $entry->paidByMember ? $entry->totalMinor : 0, isset($this->onCard[$entry->id])], $shared),
        ];

        foreach ($paid as [$day, $minor, $byCard]) {
            if ($byCard) {
                $onCardMinor += $minor;

                continue;
            }

            $expensesMinor += $minor;
            $upcomingMinor += $day > $this->today ? $minor : 0;
        }

        return new SpendingOfMonth(
            $own,
            $shared,
            $moves,
            $expensesMinor,
            array_sum(array_map(fn (MemberEntry $entry): int => $entry->paidByMember ? -$entry->totalMinor : $entry->shareMinor, $moves)),
            array_sum(array_map(fn (MemberEntry $entry): int => $entry->paidByMember ? $entry->totalMinor : 0, $moves)),
            $upcomingMinor,
            $onCardMinor,
        );
    }
}
