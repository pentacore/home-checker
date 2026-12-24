<?php

declare(strict_types=1);

namespace App\Costs;

use App\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What one non-payer transfers for a month: `parts` is the sum of their line parts, `reduction` what the fixed
 * contributions take off it, `calculated` the transfer by rule and `effective` what they actually transfer (the
 * override when there is one).
 */
final readonly class MemberTransfer
{
    public function __construct(
        public int $userId,
        public ContributionKind $kind,
        public Money $parts,
        public Money $reduction,
        public Money $calculated,
        public ?Money $override,
        public ?string $overrideReason,
        public Money $effective,
        public ?CarbonImmutable $receivedAt,
    ) {}
}
