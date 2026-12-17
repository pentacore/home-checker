<?php

declare(strict_types=1);

namespace App\Costs;

use App\Households\Household;
use App\Money\Money;
use App\Utilities\UtilityEstimator;
use App\Utilities\UtilityReading;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * What each cost item of the household amounts to in a month, from its rules and readings: nothing is converted,
 * split or stored, and no member needs to exist, so it works for a household that cannot be planned.
 *
 * `for()` loads the rules, the group names and the readings, a handful of queries however many months follow, and
 * `forMonth()` then works in memory.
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
    ) {}

    public static function for(Household $household): self
    {
        $readings = [];
        $readingsByMonth = [];

        foreach (UtilityReading::query()->whereIn('cost_item_id', $household->costItems()->select('id'))->get() as $reading) {
            $readings[$reading->cost_item_id][] = $reading;
            $readingsByMonth[$reading->cost_item_id][$reading->month->toDateString()] = $reading;
        }

        return new self(
            RuleBook::forHousehold($household),
            $household->costGroups()->pluck('name', 'id')->all(),
            $readings,
            $readingsByMonth,
        );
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
            [$original, $basis, $reading] = $this->amountOf($item, $version, $first);

            $amounts[] = new PlannedAmount(
                item: $item,
                groupName: $this->groupNames[$item->cost_group_id] ?? '',
                splitRule: $version instanceof CostItemVersion ? $version->split_rule : SplitRule::Equal,
                original: $original,
                basis: $basis,
                reading: $reading,
            );
        }

        return $amounts;
    }

    /**
     * What the item costs in the month, in its own currency, where that comes from, and the month's own reading total.
     *
     * @return array{0: Money, 1: 'rule'|'estimate'|'no_data', 2: Money|null}
     */
    private function amountOf(CostItem $item, ?CostItemVersion $version, CarbonImmutable $first): array
    {
        if ($item->utility_kind === null) {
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
