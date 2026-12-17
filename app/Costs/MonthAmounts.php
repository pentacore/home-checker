<?php

declare(strict_types=1);

namespace App\Costs;

use App\Households\Household;
use App\Money\Money;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePayments;
use App\Utilities\UtilityEstimator;
use App\Utilities\UtilityReading;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * What each cost item of the household amounts to in a month, from its rules and readings: nothing is converted,
 * split or stored, and no member needs to exist, so it works for a household that cannot be planned.
 *
 * `for()` loads the rules, the group names and the readings, a handful of queries however many months follow, and
 * `forMonth()` then works in memory. When a cost is linked to the household's mortgage `for()` also projects the mortgage's
 * baseline once, so that every month asked about afterwards finds the payment ready; a household with no linked cost reads
 * nothing of the mortgage. A caller that has already projected the baseline (the mortgage page) passes its payments in.
 */
final readonly class MonthAmounts
{
    /**
     * @param  array<int, string>  $groupNames  Group names by group id.
     * @param  array<int, list<UtilityReading>>  $readings  The readings of each utility item, by item id.
     * @param  array<int, array<string, UtilityReading>>  $readingsByMonth  The same, by item id and the first day of the month.
     */
    private function __construct(
        private RuleBook $rules,
        private array $groupNames,
        private array $readings,
        private array $readingsByMonth,
        private string $baseCurrency,
        private ?int $mortgageId,
        private ?MortgagePayments $payments,
    ) {}

    public static function for(Household $household, ?MortgagePayments $payments = null): self
    {
        $readings = [];
        $readingsByMonth = [];

        foreach (UtilityReading::query()->whereIn('cost_item_id', $household->costItems()->select('id'))->get() as $reading) {
            $readings[$reading->cost_item_id][] = $reading;
            $readingsByMonth[$reading->cost_item_id][$reading->month->toDateString()] = $reading;
        }

        $rules = RuleBook::forHousehold($household);
        $mortgage = $rules->linkedMortgageId() === null ? null : $household->mortgage()->first();

        if ($mortgage instanceof Mortgage) {
            $mortgage->setRelation('household', $household);
        }

        return new self(
            $rules,
            $household->costGroups()->pluck('name', 'id')->all(),
            $readings,
            $readingsByMonth,
            $household->base_currency,
            $mortgage?->id,
            $mortgage instanceof Mortgage ? ($payments ?? MortgagePayments::forMortgage($mortgage)) : null,
        );
    }

    /**
     * What the item amounts to in the month a date is in, as the month plans it, or null when the item makes no line there
     * (no version in force, or past its last month).
     */
    public function forItem(CostItem $item, CarbonInterface $month): ?PlannedAmount
    {
        foreach ($this->forMonth($month) as $amount) {
            if ($amount->item->id === $item->id) {
                return $amount;
            }
        }

        return null;
    }

    /**
     * The items that make a line in the month a date is in, in name order, with their amounts there.
     *
     * @return list<PlannedAmount>
     */
    public function forMonth(CarbonInterface $month): array
    {
        $first = CarbonImmutable::instance($month)->startOfMonth();
        $amounts = [];

        foreach ($this->rules->itemsActiveIn($first) as $item) {
            $version = $this->rules->versionFor($item, $first);
            [$original, $basis, $actual] = $this->amountOf($item, $version, $first);

            $amounts[] = new PlannedAmount(
                item: $item,
                groupName: $this->groupNames[$item->cost_group_id] ?? '',
                splitRule: $version instanceof CostItemVersion ? $version->split_rule : SplitRule::Equal,
                original: $original,
                basis: $basis,
                actual: $actual,
            );
        }

        return $amounts;
    }

    /**
     * The mortgage's payment in the month, when the item is linked to the household's mortgage, is a cost in the base
     * currency and the mortgage has a part active in the month. Null otherwise: before the mortgage starts and after it is
     * paid off the item's own version plans the amount.
     */
    private function mortgagePaymentOf(CostItem $item, CarbonImmutable $first): ?Money
    {
        if ($item->mortgage_id === null || $item->mortgage_id !== $this->mortgageId || $item->currency !== $this->baseCurrency) {
            return null;
        }

        return $this->payments?->plannedIn($first);
    }

    /**
     * What the item costs in the month, in its own currency, where that comes from, and what the month already counts as paid:
     * the month's own reading total, or the bank's figure for a month every part of the mortgage has reported.
     *
     * @return array{0: Money, 1: 'rule'|'estimate'|'no_data'|'mortgage', 2: Money|null}
     */
    private function amountOf(CostItem $item, ?CostItemVersion $version, CarbonImmutable $first): array
    {
        if ($item->utility_kind === null) {
            $payment = $this->mortgagePaymentOf($item, $first);

            if ($payment instanceof Money) {
                return [$payment, 'mortgage', $this->payments?->actualIn($first)];
            }

            $amount = $version?->amount;

            return $amount instanceof Money ? [$amount, 'rule', null] : [Money::zero($item->currency), 'no_data', null];
        }

        $reading = $this->readingsByMonth[$item->id][$first->toDateString()] ?? null;

        if ($reading instanceof UtilityReading) {
            return [$reading->total, 'rule', $reading->total];
        }

        $estimate = UtilityEstimator::estimateFrom($this->readings[$item->id] ?? [], $first);

        return $estimate instanceof Money ? [$estimate, 'estimate', null] : [Money::zero($item->currency), 'no_data', null];
    }
}
