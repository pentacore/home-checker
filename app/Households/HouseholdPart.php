<?php

declare(strict_types=1);

namespace App\Households;

use App\Money\Money;

/**
 * One member's part of the household's costs in one month. `amount` is in the household's base currency and set only
 * when `state` is `Amount`; it is below zero for a payer who is transferred more than the month costs. `incomplete`
 * says that a cost nothing is known about yet counts as zero in it. `stored` and `closed` are about the household's
 * month, whatever the state is.
 */
final readonly class HouseholdPart
{
    public function __construct(
        public HouseholdPartState $state,
        public ?Money $amount,
        public bool $incomplete,
        public bool $stored,
        public bool $closed,
    ) {}
}
