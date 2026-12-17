<?php

declare(strict_types=1);

namespace App\Costs;

use App\Money\Money;

/**
 * What a month adds up to, explained line by line: `total` is the full cost, `shared` what is split (the total less
 * `fromSavings`), `partnerParts` the sum of the lines' partner parts, `calculatedTransfer` those rounded up once to the
 * household's step, `transfer` what the partner actually transfers (the override when there is one) and
 * `payerRemainder` the shared amount less that transfer.
 */
final readonly class MonthTotals
{
    public function __construct(
        public Money $total,
        public Money $fromSavings,
        public Money $shared,
        public Money $partnerParts,
        public Money $calculatedTransfer,
        public Money $transfer,
        public Money $payerRemainder,
        public ?string $overrideReason,
        public ?Money $override = null,
    ) {}
}
