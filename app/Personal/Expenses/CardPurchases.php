<?php

declare(strict_types=1);

namespace App\Personal\Expenses;

use App\Models\User;
use App\Personal\PersonalMonth;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * What a person wrote down as paid by each of their cards, from the first purchase on, in the household's base currency. It
 * counts what `MonthSpending` counts as paid by a card.
 */
final class CardPurchases
{
    /**
     * @return array<string, array<string, int>> by the id of the card and month (`Y-m`)
     */
    public static function of(User $owner, CarbonImmutable $to): array
    {
        $last = $to->endOfMonth()->toDateString();
        $purchases = [];

        $own = DB::table('personal_expenses')
            ->where('user_id', $owner->id)
            ->whereNotNull('personal_debt_id')
            ->where('spent_on', '<=', $last)
            ->groupBy('personal_debt_id', 'month_key')
            ->selectRaw("personal_debt_id, to_char(spent_on, 'YYYY-MM') as month_key, sum(base_minor) as total")
            ->get();

        foreach ($own as $row) {
            $purchases[(string) $row->personal_debt_id][(string) $row->month_key] = (int) $row->total;
        }

        $marks = $owner->cardMarks()
            ->whereHas('entry', fn (Builder $entries): Builder => $entries->where('occurred_on', '<=', $last))
            ->with(['entry', 'card.rates'])
            ->get();
        $withoutLedger = $owner->personalMonths()->where('counts_ledger', false)->get(['month'])
            ->map(fn (PersonalMonth $month): string => $month->month->format('Y-m'))->all();

        foreach ($marks as $mark) {
            $month = $mark->entry->occurred_on->format('Y-m');

            if ($mark->counts() && ! in_array($month, $withoutLedger, true)) {
                $purchases[$mark->personal_debt_id][$month] = ($purchases[$mark->personal_debt_id][$month] ?? 0) + $mark->entry->base_total_minor;
            }
        }

        return $purchases;
    }

    /**
     * The first day of the month of the first purchase; null when there is none.
     *
     * @param  array<string, array<string, int>>  $purchases  as `of()` gives them
     */
    public static function firstMonth(#[SensitiveParameter] array $purchases): ?CarbonImmutable
    {
        $months = array_merge(...array_values(array_map(array_keys(...), $purchases)));

        return $months === [] ? null : CarbonImmutable::parse(min($months).'-01');
    }
}
