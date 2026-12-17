<?php

declare(strict_types=1);

namespace App\Costs;

use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Currency\CurrencyConverter;
use App\Currency\RateUnavailable;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Calculates months from the household's rules, readings and incomes without storing anything.
 *
 * `for()` loads what a plan needs, a handful of queries however many months follow, and `plan()` then works in memory:
 * a thousand months cost no more queries than one. A foreign amount is converted at today's rate, the rate asked for once
 * per currency and kept for this planner.
 */
final class MonthPlanner
{
    /** @var array<string, array{rate: string, date: CarbonImmutable}> */
    private array $rates = [];

    /**
     * @param  Collection<int, MemberIncome>  $incomes  Every income version of the two members.
     */
    private function __construct(
        private readonly Household $household,
        private readonly MonthParties $parties,
        private readonly MonthAmounts $amounts,
        private readonly Collection $incomes,
        private readonly CurrencyConverter $converter,
    ) {}

    /**
     * @throws MonthCannotBePlanned when the household has no payer or not exactly two members
     */
    public static function for(Household $household, ?CurrencyConverter $converter = null): self
    {
        $parties = MonthParties::for($household);

        return new self(
            $household,
            $parties,
            MonthAmounts::for($household),
            $parties->incomes(),
            $converter ?? resolve(CurrencyConverter::class),
        );
    }

    /**
     * The month a date is in, calculated from the rules in force on its first day.
     *
     * @throws MonthCannotBePlanned when a member has no income in force then
     * @throws RateUnavailable when a foreign amount has no rate today
     */
    public function plan(CarbonInterface $month): PlannedMonth
    {
        $first = CarbonImmutable::instance($month)->startOfMonth();
        $incomeShares = $this->parties->incomeShares($this->incomes, $first);
        $baseCurrency = $this->household->base_currency;

        $lines = [];
        $shares = [];
        $total = Money::zero($baseCurrency);

        foreach ($this->amounts->forMonth($first) as $amount) {
            [$base, $rate] = $this->inBaseCurrency($amount->original, $amount->basis);
            $rule = $amount->splitRule;
            $share = SplitCalculator::lineShare($base, Money::zero($baseCurrency), $rule, $rule->partnerRatio($incomeShares, $this->parties->partner->id));

            $lines[] = new PlannedLine(
                itemId: $amount->item->id,
                itemName: $amount->item->name,
                groupName: $amount->groupName,
                splitRule: $rule,
                original: $amount->original,
                base: $base,
                basis: $amount->basis,
                estimatedRate: $rate !== null,
                share: $share,
                rate: $rate['rate'] ?? null,
                rateDate: $rate['date'] ?? null,
            );
            $shares[] = $share;
            $total = $total->plus($base);
        }

        $totals = SplitCalculator::monthTotals(
            $shares,
            $total,
            Money::zero($baseCurrency),
            Money::of($this->household->partner_rounding_minor, $baseCurrency),
            null,
            null,
        );

        return new PlannedMonth($first, $lines, $totals, $this->parties->payer->id, $this->parties->partner->id);
    }

    /**
     * The amount in the household's base currency, with the rate it was converted at when it had to be.
     *
     * @param  'rule'|'estimate'|'no_data'|'mortgage'  $basis
     * @return array{0: Money, 1: array{rate: string, date: CarbonImmutable}|null}
     */
    private function inBaseCurrency(Money $original, string $basis): array
    {
        $baseCurrency = $this->household->base_currency;

        // Nothing to convert when the amount is in the base currency, or when there is no amount at all.
        if ($original->currency === $baseCurrency || $basis === 'no_data') {
            return [$basis === 'no_data' ? Money::zero($baseCurrency) : $original, null];
        }

        $rate = $this->rateFor($original, $baseCurrency);

        return [$this->converter->applyRate($original, $baseCurrency, $rate['rate']), $rate];
    }

    /**
     * Today's rate of a currency, asked of the converter the first time and kept.
     *
     * @return array{rate: string, date: CarbonImmutable}
     */
    private function rateFor(Money $original, string $to): array
    {
        if (! isset($this->rates[$original->currency])) {
            $conversion = $this->converter->convert($original, $to, now());
            $this->rates[$original->currency] = ['rate' => $conversion->rate, 'date' => $conversion->rateDate];
        }

        return $this->rates[$original->currency];
    }
}
