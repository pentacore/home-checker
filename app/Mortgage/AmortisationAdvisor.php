<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Costs\MonthKey;
use App\Households\Household;
use App\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Works out what the amortisation requirement asks of a household from its own data: the loan to value at the time and the
 * band it falls in under the rules in force, a fixed yearly amount of the highest credit since the valuation, what the
 * baseline plans to amortise in the next twelve months, and the months ahead in which the loan to value passes a band's edge.
 * It reads and never writes. It is guidance, not a lender's decision.
 *
 * - The valuation is the latest purchase or revaluation on or before the day; an estimate never counts, and a valuation made
 *   after the day does not exist yet.
 * - The credit is the baseline's total balance at the start of a month (the bank's figures where it has reported). The current
 *   credit is that of the current month; the peak is the highest from the month of the valuation to the current month.
 * - The band is the row of the generation in force with the highest edge strictly below the loan to value; the loan to value is
 *   compared exactly with bcmath (credit x 100 against edge x value), never as a float. A row with an edge of zero covers the
 *   rest; where no row covers the loan to value nothing is required (the advisor invents no requirement).
 * - The required amount is the peak credit x the band's percent / 100, rounded half up to a whole minor unit. It is fixed: it
 *   does not follow the balance down, only a new valuation, new borrowing or another generation change it.
 * - The planned amortisation is the baseline's amortisation of the twelve months from the current month, lump sums included
 *   (a lump sum lowers the credit and is amortisation in all but name).
 * - A crossing is looked for in the baseline's months after the current one, the loan to value of a month being its starting
 *   credit over the value `Projection::valuationAt` gives (the stored valuations that count, changed by the baseline's own
 *   valuation assumptions), under the generation in force in that month. A crossing is shown with the edge passed and the
 *   percent required from then on; at most `MAX_CROSSINGS` are listed.
 * - An exempt mortgage (a loan outside the requirement, such as one granted before the rules began) shows no requirement.
 */
final class AmortisationAdvisor
{
    /** The months of the baseline's amortisation that make the planned yearly amount, and how far ahead a crossing is a warning. */
    private const int YEAR = 12;

    /** The age in years from which a valuation may be redone, and is worth a hint. */
    private const int OLD_VALUATION_YEARS = 5;

    /** The most crossings listed. */
    private const int MAX_CROSSINGS = 24;

    public function status(Mortgage $mortgage, CarbonImmutable $today): AmortisationStatus
    {
        $household = $mortgage->household;
        $currency = $household->base_currency;
        $thisMonth = $today->startOfMonth();
        $projection = MortgageProjector::for($mortgage)->project();
        [$starts, $planned] = $this->monthly($projection);

        $currentCredit = $starts[$thisMonth->toDateString()] ?? '0';
        $plannedYearly = '0';

        for ($index = 0; $index < self::YEAR; $index++) {
            $plannedYearly = bcadd($plannedYearly, $planned[$thisMonth->addMonthsNoOverflow($index)->toDateString()] ?? '0', 0);
        }

        $valuation = $this->valuation($household, $today);
        $facts = $valuation instanceof PropertyValuation
            ? ['valuation' => $valuation, 'value' => (string) $valuation->amount_minor, 'peak' => $this->peak($starts, $valuation->valued_on->startOfMonth(), $thisMonth)]
            : null;
        /** @var array{percent: string, required: numeric-string, shortfall: numeric-string, crossings: list<array{month: string, threshold: string, new_required_percent: string}>, warnings: list<string>} $requirement */
        $requirement = ['percent' => '0.00', 'required' => '0', 'shortfall' => '0', 'crossings' => [], 'warnings' => []];

        // Nothing is asked of an exempt loan (one outside the requirement): its facts are shown, the requirement is not.
        if (! $mortgage->exempt_from_requirement) {
            $requirement = $facts !== null
                ? $this->requirement($mortgage, $projection, $starts, $facts['valuation'], $facts['value'], $facts['peak'], $currentCredit, $plannedYearly, $today)
                : [...$requirement, 'warnings' => ['no_valuation']];
        }

        $money = fn (string $minor): Money => Money::of((int) $minor, $currency);

        return new AmortisationStatus(
            $valuation?->amount,
            $valuation?->valued_on,
            $money($currentCredit),
            $facts === null ? null : $this->roundedLoanToValue($currentCredit, $facts['value']),
            $facts === null ? null : $money($facts['peak']),
            $requirement['percent'],
            $money($requirement['required']),
            $money($plannedYearly),
            $money($requirement['shortfall']),
            $mortgage->exempt_from_requirement,
            $requirement['crossings'],
            $requirement['warnings'],
        );
    }

    /**
     * The requirement of a mortgage that is under it and has a valuation that counts.
     *
     * @param  array<string, numeric-string>  $starts
     * @param  numeric-string  $value
     * @param  numeric-string  $peak
     * @param  numeric-string  $currentCredit
     * @param  numeric-string  $plannedYearly
     * @return array{percent: string, required: numeric-string, shortfall: numeric-string, crossings: list<array{month: string, threshold: string, new_required_percent: string}>, warnings: list<string>}
     */
    private function requirement(Mortgage $mortgage, Projection $projection, array $starts, PropertyValuation $valuation, string $value, string $peak, string $currentCredit, string $plannedYearly, CarbonImmutable $today): array
    {
        $rules = $this->generations($mortgage->household);
        $generation = $this->generation($rules, $today);
        $band = $this->band($generation, $currentCredit, $value);
        $percent = $band instanceof AmortisationRule ? $band->required_percent : '0.00';
        $required = (string) Money::of((int) $peak, $mortgage->household->base_currency)->multiplyBy(bcdiv($percent, '100', 4))->minor;
        $shortfall = bccomp($required, $plannedYearly, 0) > 0 ? bcsub($required, $plannedYearly, 0) : '0';
        $crossings = $generation === [] ? [] : $this->crossings($projection, $starts, $rules, $today->startOfMonth(), $currentCredit, $value);
        $warnings = [];

        if ($generation === []) {
            $warnings[] = 'no_rule';
        }

        if (bccomp($shortfall, '0', 0) > 0) {
            $warnings[] = 'below_requirement';
        }

        if ($crossings !== [] && $crossings[0]['month'] <= MonthKey::format($today->startOfMonth()->addMonthsNoOverflow(self::YEAR))) {
            $warnings[] = 'crossing_ahead';
        }

        if ($valuation->valued_on->toDateString() <= $today->subYearsNoOverflow(self::OLD_VALUATION_YEARS)->toDateString()) {
            $warnings[] = 'valuation_old';
        }

        return ['percent' => $percent, 'required' => $required, 'shortfall' => $shortfall, 'crossings' => $crossings, 'warnings' => $warnings];
    }

    /**
     * The credit at the start of each month of the projection and what is amortised in it (the amortisation and the lump sums),
     * by the first day of the month, in whole minor units as numeric strings.
     *
     * @return array{array<string, numeric-string>, array<string, numeric-string>}
     */
    private function monthly(Projection $projection): array
    {
        $starts = [];
        $planned = [];

        foreach ($projection->months as $row) {
            $key = $row->month->toDateString();
            $starts[$key] = bcadd($starts[$key] ?? '0', (string) $row->balanceStart->minor, 0);
            $planned[$key] = bcadd(bcadd($planned[$key] ?? '0', (string) $row->amortisation->minor, 0), (string) $row->lumpSum->minor, 0);
        }

        ksort($starts);

        return [$starts, $planned];
    }

    /**
     * The latest valuation that counts for the requirement on or before the day.
     */
    private function valuation(Household $household, CarbonImmutable $today): ?PropertyValuation
    {
        $kinds = array_values(array_map(
            fn (ValuationKind $kind): string => $kind->value,
            array_filter(ValuationKind::cases(), fn (ValuationKind $kind): bool => $kind->countsForAmortisation()),
        ));

        return PropertyValuation::query()
            ->whereIn('property_id', Property::query()->where('household_id', $household->id)->select('id'))
            ->whereIn('kind', $kinds)
            ->where('valued_on', '<=', $today->toDateString())
            ->latest('valued_on')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The highest credit at the start of a month from the month of the valuation to the current month.
     *
     * @param  array<string, numeric-string>  $starts
     * @return numeric-string
     */
    private function peak(array $starts, CarbonImmutable $from, CarbonImmutable $to): string
    {
        $peak = '0';

        foreach ($starts as $key => $credit) {
            if ($key >= $from->toDateString() && $key <= $to->toDateString() && bccomp($credit, $peak, 0) > 0) {
                $peak = $credit;
            }
        }

        return $peak;
    }

    /**
     * The household's rules grouped by the day they begin, the latest day first.
     *
     * @return array<string, list<AmortisationRule>>
     */
    private function generations(Household $household): array
    {
        $groups = [];

        foreach ($household->amortisationRules()->get() as $rule) {
            $groups[$rule->valid_from->toDateString()][] = $rule;
        }

        krsort($groups);

        return $groups;
    }

    /**
     * The rows of the generation in force on a day: every row with the latest `valid_from` on or before it; none when no
     * generation has begun.
     *
     * @param  array<string, list<AmortisationRule>>  $generations
     * @return list<AmortisationRule>
     */
    private function generation(array $generations, CarbonImmutable $day): array
    {
        $date = $day->toDateString();

        foreach ($generations as $from => $rows) {
            if ($from <= $date) {
                return $rows;
            }
        }

        return [];
    }

    /**
     * The band the loan to value is in: the row with the highest edge strictly below it, the row with an edge of zero covering
     * the rest. `credit / value x 100 > edge` is `credit x 100 > edge x value`, which bcmath compares exactly.
     *
     * @param  list<AmortisationRule>  $generation
     * @param  numeric-string  $credit
     * @param  numeric-string  $value
     */
    private function band(array $generation, string $credit, string $value): ?AmortisationRule
    {
        $scaled = bcmul($credit, '100', 0);
        $band = null;

        foreach ($generation as $rule) {
            $covers = bccomp($rule->ltv_over_percent, '0', 2) === 0 || bccomp($scaled, bcmul($rule->ltv_over_percent, $value, 2), 2) > 0;

            if ($covers && (! $band instanceof AmortisationRule || bccomp($rule->ltv_over_percent, $band->ltv_over_percent, 2) > 0)) {
                $band = $rule;
            }
        }

        return $band;
    }

    /**
     * The loan to value as a percent rounded up to two decimals, so that a value above an edge (which has two decimals) is
     * shown above it.
     *
     * @param  numeric-string  $credit
     * @param  numeric-string  $value
     */
    private function roundedLoanToValue(string $credit, string $value): string
    {
        $scaled = bcmul($credit, '10000', 0);
        $hundredths = bcdiv($scaled, $value, 0);

        if (bccomp(bcmod($scaled, $value), '0', 0) > 0) {
            $hundredths = bcadd($hundredths, '1', 0);
        }

        return bcdiv($hundredths, '100', 2);
    }

    /**
     * The months after the current one in which the loan to value passes the edge of a band of the generation in force then.
     * The first month is compared with the loan to value now. A month with no value to compare with is skipped.
     *
     * @param  array<string, numeric-string>  $starts
     * @param  array<string, list<AmortisationRule>>  $rules
     * @param  numeric-string  $credit
     * @param  numeric-string  $value
     * @return list<array{month: string, threshold: string, new_required_percent: string}>
     */
    private function crossings(Projection $projection, array $starts, array $rules, CarbonImmutable $thisMonth, string $credit, string $value): array
    {
        $crossings = [];
        $previousCredit = $credit;
        $previousValue = $value;

        foreach ($starts as $key => $startCredit) {
            if ($key <= $thisMonth->toDateString()) {
                continue;
            }

            $month = CarbonImmutable::parse($key);
            $worth = $projection->valuationAt($month, amortisationOnly: true);

            if (! $worth instanceof Money || $worth->minor <= 0) {
                continue;
            }

            $generation = $this->generation($rules, $month);
            $before = $this->band($generation, $previousCredit, $previousValue);
            $after = $this->band($generation, $startCredit, (string) $worth->minor);

            if (($before?->id) !== ($after?->id)) {
                $edge = match (true) {
                    ! $before instanceof AmortisationRule => $after?->ltv_over_percent,
                    ! $after instanceof AmortisationRule => $before->ltv_over_percent,
                    default => bccomp($before->ltv_over_percent, $after->ltv_over_percent, 2) >= 0 ? $before->ltv_over_percent : $after->ltv_over_percent,
                };

                $crossings[] = [
                    'month' => MonthKey::format($month),
                    'threshold' => $edge ?? '0.00',
                    'new_required_percent' => $after instanceof AmortisationRule ? $after->required_percent : '0.00',
                ];

                if (count($crossings) >= self::MAX_CROSSINGS) {
                    break;
                }
            }

            $previousCredit = $startCredit;
            $previousValue = (string) $worth->minor;
        }

        return $crossings;
    }
}
