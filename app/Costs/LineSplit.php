<?php

declare(strict_types=1);

namespace App\Costs;

use App\Money\Money;

/**
 * How one line of a month is split: the shared amount (the cost less what comes from savings) as one part per non-payer
 * sharer and the payer's part, which add up to it exactly. `parts` and `ratios` are keyed by user id.
 *
 * With three people or more, the payer's part of a line of a few öre can be -1 öre, since each other part is rounded up.
 */
final readonly class LineSplit
{
    /**
     * @param  array<int, Money>  $parts
     * @param  array<int, string>  $ratios
     */
    public function __construct(
        public Money $shared,
        public array $parts,
        public array $ratios,
        public Money $payerPart,
    ) {}
}
