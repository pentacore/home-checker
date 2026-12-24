<?php

declare(strict_types=1);

namespace App\Costs;

use App\Money\Money;

/**
 * What a month adds up to for everyone in it: `total` is the full cost, `shared` what is split (the total less
 * `fromSavings`), `fixedTotal` the sum of the fixed contributions by rule, `transfers` one per non-payer in user id
 * order and `payerRemainder` the shared amount less the effective transfers. A negative remainder is a surplus.
 *
 * `pendingConversions` is how many lines still wait for their conversion to the base currency: such a line counts
 * zero in every figure above, so while it is above zero the figures are incomplete.
 */
final readonly class MonthSplit
{
    /**
     * @param  list<MemberTransfer>  $transfers
     */
    public function __construct(
        public Money $total,
        public Money $fromSavings,
        public Money $shared,
        public Money $fixedTotal,
        public array $transfers,
        public Money $payerRemainder,
        public int $pendingConversions = 0,
    ) {}
}
