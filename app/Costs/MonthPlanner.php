<?php

declare(strict_types=1);

namespace App\Costs;

use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Currency\CurrencyConverter;
use App\Currency\RateUnavailable;
use App\Households\Household;
use App\Households\IncomeShare;
use App\Households\IncomeShareUnavailable;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use App\Utilities\UtilityEstimator;
use App\Utilities\UtilityReading;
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
     * @param  array<int, string>  $groupNames  Group names by group id.
     * @param  array<int, list<UtilityReading>>  $readings  The readings of each utility item, by item id.
     * @param  array<int, array<string, UtilityReading>>  $readingsByMonth  The same, by item id and the first day of the month.
     */
    private function __construct(
        private readonly Household $household,
        private readonly MonthParties $parties,
        private readonly RuleBook $rules,
        private readonly Collection $incomes,
        private readonly array $groupNames,
        private readonly array $readings,
        private readonly array $readingsByMonth,
        private readonly CurrencyConverter $converter,
    ) {}

    /**
     * @throws MonthCannotBePlanned when the household has no payer or not exactly two members
     */
    public static function for(Household $household, ?CurrencyConverter $converter = null): self
    {
        $parties = MonthParties::for($household);

        $readings = [];
        $readingsByMonth = [];

        foreach (UtilityReading::query()->whereIn('cost_item_id', $household->costItems()->select('id'))->get() as $reading) {
            $readings[$reading->cost_item_id][] = $reading;
            $readingsByMonth[$reading->cost_item_id][$reading->month->toDateString()] = $reading;
        }

        return new self(
            $household,
            $parties,
            RuleBook::forHousehold($household),
            MemberIncome::query()->whereIn('user_id', [$parties->payer->id, $parties->partner->id])->get(),
            $household->costGroups()->pluck('name', 'id')->all(),
            $readings,
            $readingsByMonth,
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
        $incomeShares = $this->incomeShares($first);
        $baseCurrency = $this->household->base_currency;

        $lines = [];
        $shares = [];
        $total = Money::zero($baseCurrency);

        foreach ($this->rules->itemsActiveIn($first) as $item) {
            $version = $this->rules->versionFor($item, $first);
            [$original, $basis] = $this->amountOf($item, $version, $first);
            [$base, $rate] = $this->inBaseCurrency($original, $basis);
            $rule = $version instanceof CostItemVersion ? $version->split_rule : SplitRule::Equal;
            $share = SplitCalculator::lineShare($base, Money::zero($baseCurrency), $rule, $rule->partnerRatio($incomeShares, $this->parties->partner->id));

            $lines[] = new PlannedLine(
                itemId: $item->id,
                itemName: $item->name,
                groupName: $this->groupNames[$item->cost_group_id] ?? '',
                splitRule: $rule,
                original: $original,
                base: $base,
                basis: $basis,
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
     * @return array<int, string>
     *
     * @throws MonthCannotBePlanned
     */
    private function incomeShares(CarbonImmutable $first): array
    {
        try {
            return IncomeShare::fromIncomes(collect([$this->parties->payer, $this->parties->partner]), $this->incomes, $first);
        } catch (IncomeShareUnavailable $incomeShareUnavailable) {
            throw $incomeShareUnavailable->member instanceof User
                ? MonthCannotBePlanned::noIncome($incomeShareUnavailable->member, $first)
                : MonthCannotBePlanned::zeroIncome($first);
        }
    }

    /**
     * What the item costs in the month, in its own currency, and where that comes from.
     *
     * @return array{0: Money, 1: 'rule'|'estimate'|'no_data'}
     */
    private function amountOf(CostItem $item, ?CostItemVersion $version, CarbonImmutable $first): array
    {
        if ($item->utility_kind === null) {
            $amount = $version?->amount;

            return $amount instanceof Money ? [$amount, 'rule'] : [Money::zero($item->currency), 'no_data'];
        }

        $reading = $this->readingsByMonth[$item->id][$first->toDateString()] ?? null;

        if ($reading instanceof UtilityReading) {
            return [$reading->total, 'rule'];
        }

        $estimate = UtilityEstimator::estimateFrom($this->readings[$item->id] ?? [], $first);

        return $estimate instanceof Money ? [$estimate, 'estimate'] : [Money::zero($item->currency), 'no_data'];
    }

    /**
     * The amount in the household's base currency, with the rate it was converted at when it had to be.
     *
     * @param  'rule'|'estimate'|'no_data'  $basis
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
