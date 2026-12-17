<?php

declare(strict_types=1);

namespace App\Costs;

use App\Money\Money;

/**
 * What one cost item amounts to in a month, before anything is converted or split: the amount in the item's own
 * currency, the rule it splits by, and where the amount comes from.
 *
 * `basis` is `rule` for the item's version or the month's own reading, `estimate` for a utility estimated from earlier
 * readings, `no_data` for a utility with nothing to go on, which is zero, `mortgage` for the amount the mortgage's baseline
 * projection has for the month (the item is linked to the mortgage). `actual` is what the month's line already counts as
 * paid: the month's own reading total, or what the bank was paid when every part of the mortgage has reported, if the month
 * has either.
 */
final readonly class PlannedAmount
{
    /**
     * @param  'rule'|'estimate'|'no_data'|'mortgage'  $basis
     */
    public function __construct(
        public CostItem $item,
        public string $groupName,
        public SplitRule $splitRule,
        public Money $original,
        public string $basis,
        public ?Money $actual,
    ) {}
}
