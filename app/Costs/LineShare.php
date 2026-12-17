<?php

declare(strict_types=1);

namespace App\Costs;

use App\Money\Money;

/**
 * How one line of a month is split: the shared amount (the cost less what comes from savings) as the partner's part
 * and the payer's part, which add up to it exactly. `partnerRatio` is the ratio the partner's part was taken at.
 */
final readonly class LineShare
{
    public function __construct(
        public Money $shared,
        public Money $partnerPart,
        public Money $payerPart,
        public string $partnerRatio,
    ) {}
}
