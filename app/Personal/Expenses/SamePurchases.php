<?php

declare(strict_types=1);

namespace App\Personal\Expenses;

use App\Costs\MonthStatus;
use App\Ledger\MemberEntry;
use App\Models\User;
use App\Personal\PersonalMonth;
use Carbon\CarbonImmutable;

/**
 * Purchases a person may have entered twice, once as their own and once in the ledger: they paid both, of the same amount in
 * the household's currency, within three days. Only that person is ever told, since the pair says that there is an own expense.
 */
final class SamePurchases
{
    private const int DAYS_APART = 3;

    /**
     * The pairs where either is in the month a date is in. An own expense in a closed month cannot be taken away, so nothing is
     * asked about it.
     *
     * @return list<array{expense_id: string, entry_id: int}>
     */
    public static function for(User $user, CarbonImmutable $month): array
    {
        $first = $month->startOfMonth();
        $months = [$first->subMonth(), $first, $first->addMonth()];
        $read = MonthSpending::for($user, $months[0], $months[2]);
        $closed = $user->personalMonths()->where('status', MonthStatus::Closed)->whereBetween('month', [$months[0]->toDateString(), $months[2]->toDateString()])->get()
            ->map(fn (PersonalMonth $month): string => $month->month->toDateString())->all();
        $expenses = [];
        $paid = [];

        foreach ($months as $each) {
            $spending = $read->in($each);
            $expenses = [...$expenses, ...(in_array($each->toDateString(), $closed, true) ? [] : $spending->own)];
            $paid = [...$paid, ...array_filter($spending->shared, fn (MemberEntry $entry): bool => $entry->paidByMember)];
        }

        $pairs = [];

        foreach ($expenses as $expense) {
            foreach ($paid as $entry) {
                $isOfMonth = $expense->spent_on->isSameMonth($first) || $entry->occurredOn->isSameMonth($first);

                if ($isOfMonth && $expense->base_minor === $entry->totalMinor && abs($expense->spent_on->diffInDays($entry->occurredOn)) <= self::DAYS_APART) {
                    $pairs[] = ['expense_id' => $expense->id, 'entry_id' => $entry->id];
                }
            }
        }

        return $pairs;
    }
}
