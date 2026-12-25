<?php

declare(strict_types=1);

namespace App\Costs;

use App\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One line of a planned month: what a recurring item costs in the month and how that splits.
 *
 * `original` is in the currency of the item and `base` in the household's base currency (the same amount for an item
 * in the base currency). `basis` says where the amount comes from: `rule` for the item's version or the month's own
 * reading, `estimate` for a utility estimated from earlier readings, `mortgage` for the payment of the mortgage the item is
 * linked to, `no_data` for a utility with nothing to go on, which
 * is zero. `usedMonth` is the first day of the month a utility was used in, null for any other cost. `categoryId` is the
 * category of the item. `estimatedRate` marks a foreign amount converted at today's rate, `rate` and `rateDate` being that rate.
 */
final readonly class PlannedLine
{
    /**
     * @param  'rule'|'estimate'|'no_data'|'mortgage'  $basis
     */
    public function __construct(
        public ?int $itemId,
        public string $itemName,
        public string $groupName,
        public SplitRule $splitRule,
        public Money $original,
        public ?Money $base,
        public string $basis,
        public bool $estimatedRate,
        public LineSplit $share,
        public ?string $rate = null,
        public ?CarbonImmutable $rateDate = null,
        public ?CarbonImmutable $usedMonth = null,
        public ?int $categoryId = null,
    ) {}
}
