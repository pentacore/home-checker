<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Projects a mortgage month by month under a scenario. A pure calculation over what `for()` loads once (the parts with
 * their terms, the property's valuations, the scenarios and the bank's actuals): `project()` runs no query.
 *
 * Each part runs from its opening month until its balance is zero, `MAX_MONTHS` months (100 years) have passed, or the month
 * asked for. In a month, in this order:
 * 1. lump sums of the scenario for the part are paid off its balance, at most what is left (not in a month with an actual);
 * 2. the interest is the balance left after that, times the rate in force, divided by 100 and by 12, rounded half up to a
 *    whole minor unit once for the part and the month (bcmath and integers, never a float);
 * 3. the amortisation is the planned amount or what is left, whichever is less, so the balance ends at exactly zero and
 *    never below;
 * 4. an actual for the part and month replaces the interest and the amortisation (the amortisation still at most the
 *    balance), and the balance carries on from it.
 *
 * The rate in force is the part's term in force, then the scenario's rate changes from the earliest month on: a `rate`
 * replaces the rate so far, a `delta` is added to it; the result is clamped to 0 to 100 percent. The planned
 * amortisation is the term's, or the latest amortisation change of the scenario. An assumption for a part that is not
 * the mortgage's, or one that does not fit any more, is ignored.
 */
final class MortgageProjector
{
    /** The longest a part is projected: 100 years. */
    public const int MAX_MONTHS = 1200;

    /** 12 x 100 x 10 000: a rate of four decimals as an integer of ten thousandths, per month and per percent. */
    private const string RATE_DIVISOR = '12000000';

    /** @var array<string, ProjectedActual> */
    private array $actuals = [];

    /**
     * @param  Collection<int, MortgagePart>  $parts  With their terms loaded.
     * @param  list<array{on: string, minor: int, counts: bool}>  $valuations
     * @param  Collection<int, MortgageScenario>  $scenarios
     */
    private function __construct(
        private readonly Collection $parts,
        private readonly array $valuations,
        private readonly Collection $scenarios,
        private readonly string $currency,
    ) {}

    /**
     * Loads everything a projection needs, once: the parts with their terms, the valuations of the household's property, the
     * scenarios (the baseline is made when the mortgage has none) and the bank's actuals.
     */
    public static function for(Mortgage $mortgage): self
    {
        $household = $mortgage->household;
        $parts = $mortgage->parts()->with('terms')->get();

        $valuations = PropertyValuation::query()
            ->whereIn('property_id', Property::query()->where('household_id', $household->id)->select('id'))
            ->oldest('valued_on')
            ->orderBy('id')
            ->get()
            ->map(fn (PropertyValuation $valuation): array => ['on' => $valuation->valued_on->toDateString(), 'minor' => $valuation->amount_minor, 'counts' => $valuation->counts_for_amortisation()])
            ->all();

        $scenarios = $mortgage->scenarios()->get();

        if ($scenarios->doesntContain(fn (MortgageScenario $scenario): bool => $scenario->is_baseline)) {
            $scenarios->prepend($mortgage->baseline());
        }

        $projector = new self($parts, array_values($valuations), $scenarios, $household->base_currency);

        return $projector->withActuals(self::loadActuals($parts));
    }

    /**
     * The same projector with these actuals, which replace the ones it has (`for()` loads the stored ones, once).
     *
     * @param  iterable<ProjectedActual>  $actuals
     */
    public function withActuals(iterable $actuals): self
    {
        $copy = clone $this;
        $copy->actuals = [];

        foreach ($actuals as $actual) {
            $copy->actuals[$actual->partId.'|'.$actual->month->format('Y-m')] = $actual;
        }

        return $copy;
    }

    /**
     * The scenario that is the baseline.
     */
    public function baseline(): MortgageScenario
    {
        return $this->scenarios->first(fn (MortgageScenario $scenario): bool => $scenario->is_baseline) ?? $this->scenarios->firstOrFail();
    }

    /**
     * Projects the scenario (the baseline when null), up to and including the month `$until` falls in (until every balance is
     * zero or 100 years when null).
     */
    public function project(?MortgageScenario $scenario = null, ?CarbonImmutable $until = null): Projection
    {
        $scenario ??= $this->baseline();
        $known = $this->parts->map(fn (MortgagePart $part): int => $part->id)->flip();
        $assumptions = array_values(array_filter(
            Assumption::listFrom($scenario->assumptions),
            fn (Assumption $assumption): bool => $assumption->partId === null || $known->has($assumption->partId),
        ));
        usort($assumptions, fn (Assumption $a, Assumption $b): int => $a->month->getTimestamp() <=> $b->month->getTimestamp());

        $rows = [];

        foreach ($this->parts->values() as $order => $part) {
            foreach ($this->projectPart($part, $assumptions, $until?->startOfMonth()) as $row) {
                $rows[] = [$row->month->getTimestamp(), $order, $row];
            }
        }

        usort($rows, fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $valuationAssumptions = array_values(array_filter($assumptions, fn (Assumption $assumption): bool => $assumption->type === AssumptionType::Valuation));

        return new Projection(
            array_map(fn (array $entry): ProjectedMonth => $entry[2], $rows),
            $this->currency,
            new ValuationPath($this->valuations, $valuationAssumptions, $this->currency),
            new ValuationPath(array_values(array_filter($this->valuations, fn (array $valuation): bool => $valuation['counts'])), $valuationAssumptions, $this->currency),
        );
    }

    /**
     * The bank's actuals of the mortgage's parts, in one query.
     *
     * @param  Collection<int, MortgagePart>  $parts
     * @return list<ProjectedActual>
     */
    private static function loadActuals(Collection $parts): array
    {
        $actuals = MortgageActual::query()
            ->whereIn('mortgage_part_id', $parts->map(fn (MortgagePart $part): int => $part->id)->all())
            ->get();

        return array_values($actuals->map(fn (MortgageActual $actual): ProjectedActual => $actual->projected())->all());
    }

    /**
     * @param  list<Assumption>  $assumptions  Every assumption of the scenario, earliest month first.
     * @return list<ProjectedMonth>
     */
    private function projectPart(MortgagePart $part, array $assumptions, ?CarbonImmutable $until): array
    {
        /** @var list<array{from: CarbonImmutable, rate: numeric-string, amortisation: int}> $terms */
        $terms = $part->terms
            ->sortBy(fn (MortgagePartTerm $term): string => $term->valid_from->toDateString())
            ->values()
            ->map(fn (MortgagePartTerm $term): array => ['from' => $term->valid_from, 'rate' => bcadd(is_numeric($term->rate) ? $term->rate : '0', '0', 4), 'amortisation' => $term->monthly_amortisation_minor])
            ->all();

        // A part with no term has no rate; there is nothing to project. Before its first term a part is not projected, its
        // opening balance waits for it.
        if ($terms === [] || $part->opening_balance_minor <= 0) {
            return [];
        }

        $rateChanges = array_values(array_filter($assumptions, fn (Assumption $a): bool => $a->type === AssumptionType::RateChange && ($a->partId === null || $a->partId === $part->id)));
        $amortisationChanges = array_values(array_filter($assumptions, fn (Assumption $a): bool => $a->type === AssumptionType::AmortisationChange && $a->partId === $part->id));
        /** @var array<string, numeric-string> $lumpSums */
        $lumpSums = [];

        foreach ($assumptions as $assumption) {
            if ($assumption->type === AssumptionType::LumpSum && $assumption->partId === $part->id && $assumption->amountMinor !== null) {
                $key = $assumption->month->toDateString();
                $lumpSums[$key] = bcadd($lumpSums[$key] ?? '0', (string) $assumption->amountMinor, 0);
            }
        }

        $start = $part->opening_month->greaterThan($terms[0]['from']) ? $part->opening_month : $terms[0]['from'];
        $balance = (string) $part->opening_balance_minor;
        $rows = [];
        $current = 0;

        // The changes are sorted by month, so each is passed once: the state they leave is the latest `rate` (null while the
        // term's rate is used), the `delta`s added since it, and the latest amortisation change.
        $nextRate = 0;
        $nextAmortisation = 0;
        /** @var numeric-string|null $rateOverride */
        $rateOverride = null;
        /** @var numeric-string $deltaSum */
        $deltaSum = '0';
        $plannedOverride = null;

        for ($index = 0; $index < self::MAX_MONTHS && bccomp($balance, '0', 0) > 0; $index++) {
            $month = $start->addMonthsNoOverflow($index);

            if ($until instanceof CarbonImmutable && $month->greaterThan($until)) {
                break;
            }

            $day = $month->toDateString();

            while (isset($terms[$current + 1]) && $terms[$current + 1]['from']->toDateString() <= $day) {
                $current++;
            }

            while (isset($rateChanges[$nextRate]) && $rateChanges[$nextRate]->month->toDateString() <= $day) {
                $change = $rateChanges[$nextRate++];

                if ($change->rate !== null) {
                    $rateOverride = $change->rate;
                    $deltaSum = '0';
                } else {
                    $deltaSum = bcadd($deltaSum, $change->delta ?? '0', 4);
                }
            }

            while (isset($amortisationChanges[$nextAmortisation]) && $amortisationChanges[$nextAmortisation]->month->toDateString() <= $day) {
                $plannedOverride = (string) ($amortisationChanges[$nextAmortisation++]->monthlyAmortisationMinor ?? 0);
            }

            $rate = $this->clamp(bcadd($rateOverride ?? $terms[$current]['rate'], $deltaSum, 4));
            $planned = $plannedOverride ?? (string) $terms[$current]['amortisation'];

            $actual = $this->actuals[$part->id.'|'.$month->format('Y-m')] ?? null;
            $lump = $actual instanceof ProjectedActual ? '0' : $this->least($lumpSums[$day] ?? '0', $balance);
            $afterLump = bcsub($balance, $lump, 0);

            if ($actual instanceof ProjectedActual) {
                $interest = (string) $actual->interestMinor;
                $amortisation = $this->least((string) $actual->amortisationMinor, $afterLump);
            } else {
                $interest = $this->interest($afterLump, $rate);
                $amortisation = $this->least($planned, $afterLump);
            }

            $end = bcsub($afterLump, $amortisation, 0);

            $rows[] = new ProjectedMonth(
                $month,
                $part->id,
                Money::of((int) $balance, $this->currency),
                Money::of((int) $lump, $this->currency),
                Money::of((int) $interest, $this->currency),
                Money::of((int) $amortisation, $this->currency),
                Money::of((int) $end, $this->currency),
                $rate,
                $actual instanceof ProjectedActual,
            );

            $balance = $end;
        }

        return $rows;
    }

    /**
     * The interest of a month: `balance x rate / 100 / 12`, rounded half up to a whole minor unit, in integers: the rate as
     * ten thousandths, so the quotient is `balance x ten-thousandths / 12 000 000`, rounded once.
     *
     * @param  numeric-string  $balance
     * @param  numeric-string  $rate
     */
    private function interest(string $balance, string $rate): string
    {
        $numerator = bcmul($balance, bcmul($rate, '10000', 0), 0);

        return bcdiv(bcadd(bcmul($numerator, '2', 0), self::RATE_DIVISOR, 0), bcmul(self::RATE_DIVISOR, '2', 0), 0);
    }

    /**
     * A rate held to 0 to 100 percent, four decimals.
     *
     * @param  numeric-string  $rate
     * @return numeric-string
     */
    private function clamp(string $rate): string
    {
        if (bccomp($rate, '0', 4) < 0) {
            return '0.0000';
        }

        return bccomp($rate, '100', 4) > 0 ? '100.0000' : bcadd($rate, '0', 4);
    }

    /**
     * @param  numeric-string  $a
     * @param  numeric-string  $b
     * @return numeric-string
     */
    private function least(string $a, string $b): string
    {
        return bccomp($a, $b, 0) <= 0 ? $a : $b;
    }
}
