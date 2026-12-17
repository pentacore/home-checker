<?php

declare(strict_types=1);

namespace App\Statistics;

use App\Costs\MonthKey;
use App\Households\Household;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgageProjector;
use App\Mortgage\ProjectedMonth;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * The mortgage's interest and amortisation month by month over a range, in total and per loan part: the bank's figures for a
 * month and part that has them (`actual`), the baseline projection's for the others. Unlike every other statistic it may
 * reach into the future, since the projection does; it reads nothing from closed months.
 *
 * Calculated on request with the projector the mortgage page uses, loaded once, and nothing is stored: the baseline scenario
 * is read with `Mortgage::baseline()` and never made here. A month the whole mortgage reported is `actual`; a month with
 * one part still projected is not, and its parts say which. A part that is paid off or not yet open has no row in a month,
 * and a month with no row at all is not in the answer. Lump sums are not part of the amortisation: the figure is the instalment.
 *
 * @phpstan-type Interest array{currency: string, parts: list<array{id: int, name: string}>, months: list<array{month: string, interest: int, amortisation: int, payment: int, actual: bool, parts: list<array{part_id: int, interest: int, amortisation: int, actual: bool}>}>, totals: array{months: list<string>, actual_months: list<string>, interest: int, amortisation: int, payment: int}}
 */
final class InterestSeries
{
    /** How many months the default range reaches before and after the current month. */
    public const int DEFAULT_REACH = 12;

    /**
     * The range for the end the caller gave and a default for the other: the reach of `DEFAULT_REACH` months on both sides of the
     * current month when it gave neither, and as long as that whole window from the end it gave when it gave one.
     *
     * @throws ValidationException when the range runs backwards or holds more than `MonthRange::MAX_MONTHS` months
     */
    public static function range(?CarbonImmutable $from, ?CarbonImmutable $to, CarbonImmutable $today): MonthRange
    {
        $window = self::DEFAULT_REACH * 2;

        return match (true) {
            $from instanceof CarbonImmutable && $to instanceof CarbonImmutable => MonthRange::between($from, $to, 'to'),
            $from instanceof CarbonImmutable => MonthRange::between($from, $from->addMonthsNoOverflow($window), 'from'),
            $to instanceof CarbonImmutable => MonthRange::between($to->subMonthsNoOverflow($window), $to, 'to'),
            default => MonthRange::between($today->startOfMonth()->subMonthsNoOverflow(self::DEFAULT_REACH), $today->startOfMonth()->addMonthsNoOverflow(self::DEFAULT_REACH), 'to'),
        };
    }

    /**
     * @return Interest
     */
    public static function load(Household $household, MonthRange $range): array
    {
        $currency = $household->base_currency;
        $empty = ['currency' => $currency, 'parts' => [], 'months' => [], 'totals' => ['months' => [], 'actual_months' => [], 'interest' => 0, 'amortisation' => 0, 'payment' => 0]];
        $mortgage = $household->mortgage()->first();

        if (! $mortgage instanceof Mortgage) {
            return $empty;
        }

        $mortgage->setRelation('household', $household);
        $projector = MortgageProjector::for($mortgage);
        $projection = $projector->project($projector->baseline(), $range->to);

        /** @var array<string, list<ProjectedMonth>> $byMonth */
        $byMonth = [];

        foreach ($projection->months as $row) {
            if ($row->month->lessThan($range->from) || $row->month->greaterThan($range->to)) {
                continue;
            }

            $byMonth[MonthKey::format($row->month)][] = $row;
        }

        ksort($byMonth);

        $months = [];
        $totals = $empty['totals'];

        foreach ($byMonth as $key => $rows) {
            $interest = array_sum(array_map(fn (ProjectedMonth $row): int => $row->interest->minor, $rows));
            $amortisation = array_sum(array_map(fn (ProjectedMonth $row): int => $row->amortisation->minor, $rows));
            $actual = array_all($rows, fn (ProjectedMonth $row): bool => $row->actual);

            $months[] = [
                'month' => $key,
                'interest' => $interest,
                'amortisation' => $amortisation,
                'payment' => $interest + $amortisation,
                'actual' => $actual,
                'parts' => array_map(fn (ProjectedMonth $row): array => [
                    'part_id' => $row->partId,
                    'interest' => $row->interest->minor,
                    'amortisation' => $row->amortisation->minor,
                    'actual' => $row->actual,
                ], $rows),
            ];

            $totals['months'][] = $key;
            $totals['interest'] += $interest;
            $totals['amortisation'] += $amortisation;
            $totals['payment'] += $interest + $amortisation;

            if ($actual) {
                $totals['actual_months'][] = $key;
            }
        }

        return [
            'currency' => $currency,
            'parts' => array_values($mortgage->parts()->get()->map(fn (MortgagePart $part): array => ['id' => $part->id, 'name' => $part->name])->all()),
            'months' => $months,
            'totals' => $totals,
        ];
    }
}
