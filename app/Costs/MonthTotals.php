<?php

declare(strict_types=1);

namespace App\Costs;

use App\Money\Money;

/**
 * What a month adds up to, explained line by line: `total` is the full cost, `shared` what is split (the total less
 * `fromSavings`), `partnerParts` the sum of the lines' partner parts, `calculatedTransfer` those rounded up once to the
 * household's step, `transfer` what the partner actually transfers (the override when there is one) and
 * `payerRemainder` the shared amount less that transfer.
 *
 * `pendingConversions` is how many lines still wait for their conversion to the base currency: such a line counts
 * zero in every figure above, so while it is above zero the figures are incomplete. Always 0 for a planned month.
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
        public int $pendingConversions = 0,
    ) {}

    /**
     * The same totals, flagged with the lines that wait for a conversion.
     */
    public function withPendingConversions(int $pendingConversions): self
    {
        return new self(
            $this->total,
            $this->fromSavings,
            $this->shared,
            $this->partnerParts,
            $this->calculatedTransfer,
            $this->transfer,
            $this->payerRemainder,
            $this->overrideReason,
            $this->override,
            $pendingConversions,
        );
    }
}
