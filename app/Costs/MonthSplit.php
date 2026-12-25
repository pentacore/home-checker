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

    /**
     * What one person transfers; null for the payer and for anyone who takes no part.
     */
    public function transferOf(int $userId): ?MemberTransfer
    {
        return array_find($this->transfers, fn (MemberTransfer $transfer): bool => $transfer->userId === $userId);
    }

    /**
     * The same month as it is stored: with the number of lines that wait for a conversion and, for a closed month, the
     * shared total it froze, which the payer's remainder then follows.
     */
    public function asStored(int $pendingConversions, ?Money $frozenShared): self
    {
        $shared = $frozenShared ?? $this->shared;

        return new self(
            $this->total,
            $this->fromSavings,
            $shared,
            $this->fixedTotal,
            $this->transfers,
            $this->payerRemainder->plus($shared->minus($this->shared)),
            $pendingConversions,
        );
    }
}
