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
 * per currency and kept for this planner, also when it cannot be had: the source may take long to say so.
 */
final class MonthPlanner
{
    /** @var array<string, array{rate: string, date: CarbonImmutable}|RateUnavailable> */
    private array $rates = [];

    /**
     * @param  Collection<int, MemberIncome>  $incomes  Every income version of the household's members.
     */
    private function __construct(
        private readonly Household $household,
        private readonly HouseholdParticipants $participants,
        private readonly MonthAmounts $amounts,
        private readonly Collection $incomes,
        private readonly CurrencyConverter $converter,
    ) {}

    /**
     * @throws MonthCannotBePlanned when the household has no payer
     */
    public static function for(Household $household, ?CurrencyConverter $converter = null): self
    {
        $participants = HouseholdParticipants::for($household);
        // A household without a payer cannot plan any month, so it is told before the first one is asked for.
        $participants->payer();

        return new self(
            $household,
            $participants,
            MonthAmounts::for($household),
            MemberIncome::query()->whereIn('user_id', $household->members()->select('id'))->get(),
            $converter ?? resolve(CurrencyConverter::class),
        );
    }

    /**
     * The month a date is in, calculated from the rules in force on its first day.
     *
     * @throws MonthCannotBePlanned when there are several sharers and one has no income in force then
     * @throws RateUnavailable when a foreign amount has no rate today
     */
    public function plan(CarbonInterface $month): PlannedMonth
    {
        $first = CarbonImmutable::instance($month)->startOfMonth();
        $parties = $this->participants->inMonth($first);
        $incomeShares = $parties->incomeShares($this->incomes, $first);
        $baseCurrency = $this->household->base_currency;

        $lines = [];
        $shares = [];
        $total = Money::zero($baseCurrency);

        foreach ($this->amounts->forMonth($first) as $amount) {
            [$base, $rate] = $this->inBaseCurrency($amount->original, $amount->basis);
            $share = MonthSplitter::line($base, Money::zero($baseCurrency), $parties->ratios($amount->splitRule, $incomeShares));

            $lines[] = new PlannedLine(
                itemId: $amount->item->id,
                itemName: $amount->item->name,
                groupName: $amount->groupName,
                splitRule: $amount->splitRule,
                original: $amount->original,
                base: $base,
                basis: $amount->basis,
                estimatedRate: $rate !== null,
                share: $share,
                rate: $rate['rate'] ?? null,
                rateDate: $rate['date'] ?? null,
                usedMonth: $amount->item->usedMonth($first),
                categoryId: $amount->item->category_id,
            );
            $shares[] = $share;
            $total = $total->plus($base);
        }

        $split = MonthSplitter::month(
            $shares,
            $total,
            Money::zero($baseCurrency),
            Money::of($this->household->transfer_rounding_minor, $baseCurrency),
            $parties->participants,
        );

        return new PlannedMonth($first, $lines, $split, $parties->payer->id);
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
     *
     * @throws RateUnavailable when the source has no rate, now or the first time it was asked
     */
    private function rateFor(Money $original, string $to): array
    {
        if (! isset($this->rates[$original->currency])) {
            try {
                $conversion = $this->converter->convert($original, $to, now());
                $this->rates[$original->currency] = ['rate' => $conversion->rate, 'date' => $conversion->rateDate];
            } catch (RateUnavailable $rateUnavailable) {
                $this->rates[$original->currency] = $rateUnavailable;
            }
        }

        $rate = $this->rates[$original->currency];

        return $rate instanceof RateUnavailable ? throw $rate : $rate;
    }
}
