<?php

declare(strict_types=1);

namespace App\Costs;

use App\Money\Money;

/**
 * What one cost item amounts to in a month, before anything is converted or split: the amount in the item's own
 * currency, the rule it splits by, and where the amount comes from.
 *
 * `basis` is `rule` for the item's version or the month's own reading, `estimate` for a utility estimated from earlier
 * readings, `no_data` for a utility with nothing to go on, which is zero. `reading` is the month's own reading total, if
 * the month has one.
 */
final readonly class PlannedAmount
{
    /**
     * @param  'rule'|'estimate'|'no_data'  $basis
     */
    public function __construct(
        public CostItem $item,
        public string $groupName,
        public SplitRule $splitRule,
        public Money $original,
        public string $basis,
        public ?Money $reading,
    ) {}
}
