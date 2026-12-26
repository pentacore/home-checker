<?php

declare(strict_types=1);

namespace App\Statistics;

use App\Costs\MonthStatus;
use App\Households\Household;
use App\Ledger\EntryKind;
use App\Ledger\PartyType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Where the household's money went, by category, in each stored month of a range, open or closed: its costs in full, and of
 * the ledger's expenses that at least two members have a share in, the shares of the members, deactivated or not. It is
 * made from what is the household's alone, so nothing private can be in it or change it: not an own expense, nor what a card paid.
 *
 * All figures are in the base currency, in minor units. `from_savings` is the part of the costs paid from savings, which the
 * total has too (never more than a line cost). A line has the category its cost has today, or its own when it was added to
 * the month by itself. `incomplete` says that a cost waits for its exchange rate or has no reading to go on, and counts as
 * zero: never compare such a month with another.
 *
 * @phpstan-type CategoryMonth array{month: string, closed: bool, total: int, from_savings: int, incomplete: bool, rows: list<array{category_id: int|null, amount: int}>}
 */
final readonly class CategorySeries
{
    /** How many months are read when the range is not given in full. */
    private const int DEFAULT_MONTHS = 12;

    /**
     * @param  list<CategoryMonth>  $months  the earliest first; the rows the largest first, and what has no category last
     */
    private function __construct(public array $months) {}

    /**
     * The range asked for. What is left out is filled in with `DEFAULT_MONTHS` months, up to the present one when neither is given.
     */
    public static function range(?CarbonImmutable $from, ?CarbonImmutable $to, CarbonImmutable $today): MonthRange
    {
        $reach = self::DEFAULT_MONTHS - 1;

        return match (true) {
            $from instanceof CarbonImmutable && $to instanceof CarbonImmutable => MonthRange::between($from, $to, 'to'),
            $from instanceof CarbonImmutable => MonthRange::between($from, $from->addMonthsNoOverflow($reach), 'from'),
            default => MonthRange::between(($to ?? $today)->startOfMonth()->subMonthsNoOverflow($reach), $to ?? $today, 'to'),
        };
    }

    /**
     * Three queries for any range.
     */
    public static function for(Household $household, MonthRange $range): self
    {
        $stored = DB::table('cost_months')
            ->where('household_id', $household->id)
            ->whereBetween('month', [$range->from->toDateString(), $range->to->toDateString()])
            ->orderBy('month')
            ->selectRaw("to_char(month, 'YYYY-MM') as month_key, status")
            ->get();
        $amounts = [];
        $fromSavings = [];
        $incomplete = [];

        foreach (self::costs($household, $range)->get() as $row) {
            $month = (string) $row->month_key;
            $amounts[$month][(int) $row->category_id] = (int) $row->amount;
            $fromSavings[$month] = ($fromSavings[$month] ?? 0) + (int) $row->from_savings;
            $incomplete[$month] = ($incomplete[$month] ?? false) || (bool) $row->incomplete;
        }

        foreach (self::shared($household, $range)->get() as $row) {
            $month = (string) $row->month_key;
            $amounts[$month][(int) $row->category_id] = ($amounts[$month][(int) $row->category_id] ?? 0) + (int) $row->amount;
        }

        return new self(array_values($stored->map(function (object $month) use ($amounts, $fromSavings, $incomplete): array {
            $key = (string) $month->month_key;
            $rows = self::rows($amounts[$key] ?? []);

            return [
                'month' => $key,
                'closed' => $month->status === MonthStatus::Closed->value,
                'total' => array_sum(array_column($rows, 'amount')),
                'from_savings' => $fromSavings[$key] ?? 0,
                'incomplete' => $incomplete[$key] ?? false,
                'rows' => $rows,
            ];
        })->all()));
    }

    /**
     * What the lines of the stored months cost.
     */
    private static function costs(Household $household, MonthRange $range): Builder
    {
        // As `StoredMonthView::basis()` tells that nothing is known about a line.
        $unread = 'l.actual_minor is null and l.planned_minor = 0 and not l.planned_from_mortgage and i.utility_kind is not null';

        return DB::table('cost_months as m')
            ->join('cost_month_lines as l', 'l.cost_month_id', '=', 'm.id')
            ->leftJoin('cost_items as i', 'i.id', '=', 'l.cost_item_id')
            ->where('m.household_id', $household->id)
            ->whereBetween('m.month', [$range->from->toDateString(), $range->to->toDateString()])
            ->groupBy('month_key')
            ->groupByRaw('2')
            ->selectRaw(<<<SQL
                to_char(m.month, 'YYYY-MM') as month_key,
                case when i.id is null then l.category_id else i.category_id end as category_id,
                sum(coalesce(l.base_minor, 0)) as amount,
                sum(least(l.from_savings_minor, coalesce(l.base_minor, 0))) as from_savings,
                bool_or(l.base_minor is null or ({$unread})) as incomplete
                SQL);
    }

    /**
     * What the members hold of the expenses that at least two of them have a share in.
     */
    private static function shared(Household $household, MonthRange $range): Builder
    {
        $entries = DB::table('ledger_entries as e')
            ->join('ledger_shares as s', 's.ledger_entry_id', '=', 'e.id')
            ->where('e.household_id', $household->id)
            ->where('e.kind', EntryKind::Expense->value)
            ->whereBetween('e.occurred_on', [$range->from->toDateString(), $range->to->endOfMonth()->toDateString()])
            ->where('s.party_type', PartyType::Member->value)
            ->where('s.amount_minor', '>', 0)
            ->groupBy('e.id')
            ->havingRaw('count(distinct s.party_id) >= 2')
            ->selectRaw("to_char(e.occurred_on, 'YYYY-MM') as month_key, e.category_id, sum(s.base_amount_minor) as shares");

        return DB::query()->fromSub($entries, 'shared')
            ->groupBy('month_key', 'category_id')
            ->selectRaw('month_key, category_id, sum(shares) as amount');
    }

    /**
     * @param  array<int, int>  $amounts  by category, 0 for none
     * @return list<array{category_id: int|null, amount: int}>
     */
    private static function rows(array $amounts): array
    {
        $rows = [];

        foreach (array_filter($amounts) as $category => $amount) {
            $rows[] = ['category_id' => $category === 0 ? null : $category, 'amount' => $amount];
        }

        usort($rows, fn (array $a, array $b): int => [$a['category_id'] === null, $b['amount'], $a['category_id']] <=> [$b['category_id'] === null, $a['amount'], $b['category_id']]);

        return $rows;
    }
}
