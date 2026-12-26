<?php

declare(strict_types=1);

namespace App\Households;

use App\Money\Money;

/**
 * One member's part of the household's costs in one month. `amount` is in the household's base currency and set only
 * when `state` is `Amount`; it is below zero for a payer who is transferred more than the month costs. `incomplete`
 * says that a cost nothing is known about yet counts as zero in it. `stored` and `closed` are about the household's
 * month, whatever the state is.
 *
 * `lines` is what the member's part is made of. It is null when it was not asked for, for a contributor or a fixed amount, who
 * do not see the costs behind it, and when the shares cannot be worked out although the amount is known, which `sharesUnknown`
 * says. The shares need not add
 * up to the amount: a transfer is rounded, lowered by fixed contributions or set by hand.
 */
final readonly class HouseholdPart
{
    /**
     * @param  list<HouseholdPartLine>|null  $lines
     */
    public function __construct(
        public HouseholdPartState $state,
        public ?Money $amount,
        public bool $incomplete,
        public bool $stored,
        public bool $closed,
        public ?array $lines = null,
        public bool $sharesUnknown = false,
    ) {}
}
