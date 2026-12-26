<?php

declare(strict_types=1);

namespace App\Personal;

use App\Models\User;
use App\Personal\Expenses\ExpenseList;
use App\Personal\Overview\PersonalOverview;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The only way someone reads the expenses of another person, or a figure they are in. The share is what `PersonalAccess` gives, and
 * the owner must have said yes to this as well: a page shared before there were expenses gives what it did then.
 *
 * With a yes a manager sees what the owner sees, but for what changed in the ledger after a month was closed. A contributor does
 * not see the household's ledger or its costs, so they get the entries they have a part in (`SeenEntries`), the rest as one
 * figure, and the household as one row.
 */
final class SharedExpenses
{
    /**
     * Where the owner's money went, in the twelve months that end with the one a date is in.
     *
     * @throws ModelNotFoundException when the share does not include it, as when there is none
     */
    public static function overview(User $caller, PersonalShare $share, CarbonImmutable $month): PersonalOverview
    {
        self::refuseUnlessIncluded($share);

        return PersonalOverview::of($share->owner, $month, self::seen($caller, $month->startOfMonth()->subMonths(PersonalOverview::MONTHS - 1), $month));
    }

    /**
     * The owner's expenses in the month a date is in, their own and their shares of the shared ones.
     *
     * @throws ModelNotFoundException as `overview()`
     */
    public static function expenses(User $caller, PersonalShare $share, CarbonImmutable $month): ExpenseList
    {
        self::refuseUnlessIncluded($share);

        return ExpenseList::in($share->owner, $month, self::seen($caller, $month->startOfMonth(), $month));
    }

    /**
     * The month a date is in, for anyone who may see the whole page.
     *
     * @throws ModelNotFoundException when there is no such month, or less than the whole page is shared
     */
    public static function month(User $caller, PersonalShare $share, CarbonImmutable $month): SharedMonth
    {
        self::refuseUnlessWhole($share);

        return self::shown($caller, $share, PersonalMonths::showOrFail($share->owner, $month));
    }

    /**
     * The months to come, for anyone who may see the whole page.
     *
     * @return list<SharedMonth>
     *
     * @throws ModelNotFoundException when less than the whole page is shared
     */
    public static function coming(User $caller, PersonalShare $share): array
    {
        self::refuseUnlessWhole($share);

        return array_map(fn (PersonalMonthView $month): SharedMonth => self::shown($caller, $share, $month), PersonalMonths::coming($share->owner));
    }

    private static function shown(User $caller, PersonalShare $share, PersonalMonthView $month): SharedMonth
    {
        return match (true) {
            ! $share->includesExpenses() => new SharedMonth($month->beforeExpenses(), includesExpenses: false),
            $caller->isManager() => new SharedMonth($month->forManager(), includesExpenses: true),
            default => new SharedMonth($month->forContributor(), includesExpenses: true, hidesLedger: true, ledger: $month->ledger()),
        };
    }

    /**
     * What a contributor may read of the ledger from the first day of one month to the end of that of a date; null for a manager,
     * who sees all of it.
     */
    private static function seen(User $caller, CarbonImmutable $from, CarbonImmutable $to): ?SeenEntries
    {
        return $caller->isManager() ? null : SeenEntries::by($caller, $from, $to->endOfMonth());
    }

    private static function refuseUnlessIncluded(PersonalShare $share): void
    {
        throw_unless($share->includesExpenses(), new ModelNotFoundException()->setModel(PersonalShare::class));
    }

    private static function refuseUnlessWhole(PersonalShare $share): void
    {
        throw_unless($share->level === ShareLevel::All, new ModelNotFoundException()->setModel(PersonalShare::class));
    }
}
