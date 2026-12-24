<?php

declare(strict_types=1);

namespace App\Statistics;

use App\Costs\CostMonthMember;
use App\Costs\MonthKey;
use App\Costs\MonthStatus;
use App\Costs\Participant;
use App\Households\Household;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The closed months of one household and the lines they froze: the one scope every statistic reads from.
 *
 * A month that is open or only planned never enters a figure. Reads are plain grouped queries over `cost_months` and
 * `cost_month_lines` (alias `m` and `l`), so a statistic runs the same few queries for any range, and they write nothing.
 */
final readonly class ClosedMonths
{
    /** How many of the latest closed months a statistic reads when no range is asked for. */
    public const int DEFAULT_MONTHS = 12;

    public function __construct(public Household $household) {}

    /**
     * The range to read: the one asked for, with a missing end filled in from the household's closed months. With neither end
     * it is the latest `DEFAULT_MONTHS` closed months (the calendar gaps between them stay gaps); with `$to` only, the
     * latest `DEFAULT_MONTHS` closed months up to it (at most 240 months before the end, so a request without a range is never refused);
     * with `$from` only, from it to the latest closed month. Null when
     * there is no closed month to anchor on.
     *
     * @throws ValidationException when the range holds more than `MonthRange::MAX_MONTHS` months
     */
    public function resolve(?CarbonImmutable $from, ?CarbonImmutable $to): ?MonthRange
    {
        if ($from instanceof CarbonImmutable && $to instanceof CarbonImmutable) {
            return MonthRange::between($from, $to, 'to');
        }

        if ($from instanceof CarbonImmutable) {
            $latest = $this->latest();

            return $latest instanceof CarbonImmutable ? MonthRange::between($from, $latest->max($from), 'from') : null;
        }

        $query = $this->months()->orderByDesc('m.month')->limit(self::DEFAULT_MONTHS);

        if ($to instanceof CarbonImmutable) {
            $query->where('m.month', '<=', $to->startOfMonth()->toDateString());
        }

        $dates = $query->pluck('m.month')->map(fn (mixed $date): CarbonImmutable => self::date(is_string($date) ? $date : ''))->values();
        $latest = $dates->first();
        $earliest = $dates->last();

        if (! $latest instanceof CarbonImmutable || ! $earliest instanceof CarbonImmutable) {
            return null;
        }

        // A range that was filled in never fails: 12 closed months far apart are cut to the 240 months before the end.
        $end = $to instanceof CarbonImmutable ? $to : $latest;

        return MonthRange::between($earliest->max($end->startOfMonth()->subMonthsNoOverflow(MonthRange::MAX_MONTHS - 1)), $end, 'to');
    }

    /**
     * The first day of the latest closed month; null when there is none.
     */
    public function latest(): ?CarbonImmutable
    {
        $latest = $this->months()->max('m.month');

        return is_string($latest) ? self::date($latest) : null;
    }

    /**
     * Whether the household closed this month.
     */
    public function isClosed(CarbonImmutable $month): bool
    {
        return $this->months()->where('m.month', $month->startOfMonth()->toDateString())->exists();
    }

    /**
     * The closed months of the range with their people and what they froze, the earliest first: three queries for any range.
     *
     * @return list<ClosedMonth>
     */
    public function inRange(MonthRange $range): array
    {
        $rows = $this->months()
            ->whereBetween('m.month', [$range->from->toDateString(), $range->to->toDateString()])
            ->orderBy('m.month')
            ->selectRaw("m.id, to_char(m.month, 'YYYY-MM') as month_key, m.payer_id, m.shared_total_minor")
            ->get();
        $participants = CostMonthMember::query()
            ->whereIn('cost_month_id', $rows->pluck('id'))
            ->orderBy('user_id')
            ->get()
            ->groupBy('cost_month_id');
        $partRows = $this->linesIn($range)
            ->join('cost_month_line_shares as s', 's.cost_month_line_id', '=', 'l.id')
            ->groupBy('m.id', 's.user_id')
            ->orderBy('s.user_id')
            ->selectRaw('m.id, s.user_id, sum(s.part_minor) as parts')
            ->get();
        $parts = [];

        foreach ($partRows as $part) {
            $parts[(int) $part->id][(int) $part->user_id] = (int) $part->parts;
        }

        return array_values($rows->map(fn (object $row): ClosedMonth => new ClosedMonth(
            (int) $row->id,
            (string) $row->month_key,
            (int) $row->payer_id,
            $row->shared_total_minor === null ? null : (int) $row->shared_total_minor,
            array_values(($participants[$row->id] ?? collect())->map(fn (CostMonthMember $member): Participant => $member->toParticipant($this->household->base_currency))->all()),
            $parts[(int) $row->id] ?? [],
        ))->all());
    }

    /**
     * The closed months of the household, as a query: alias `m`.
     */
    public function months(): Builder
    {
        return DB::table('cost_months as m')
            ->where('m.household_id', $this->household->id)
            ->where('m.status', MonthStatus::Closed->value);
    }

    /**
     * The lines of the closed months of the household, as a query: alias `l` for the lines and `m` for their months. Add what
     * to select, the months to read and what to group by.
     */
    public function lines(): Builder
    {
        return $this->months()->join('cost_month_lines as l', 'l.cost_month_id', '=', 'm.id');
    }

    /**
     * The same query limited to the months of a range.
     */
    public function linesIn(MonthRange $range): Builder
    {
        return $this->lines()->whereBetween('m.month', [$range->from->toDateString(), $range->to->toDateString()]);
    }

    /**
     * The month a `Y-m-d` date from the database is the first day of.
     */
    public static function date(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10)) ?: throw new InvalidArgumentException(sprintf('"%s" is not a date.', $date));
    }

    /**
     * The `YYYY-MM` key of a month, for the code that builds a row from it.
     */
    public static function key(CarbonImmutable $month): string
    {
        return MonthKey::format($month);
    }
}
