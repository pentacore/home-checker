<?php

declare(strict_types=1);

namespace App\Costs;

use App\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A non-payer in one month. `fixed` is the amount by rule of a fixed contribution, `override` what the person really
 * transferred, with its reason, and `frozen` the calculated transfer a closed month stored.
 */
final readonly class Participant
{
    public function __construct(
        public int $userId,
        public ContributionKind $kind,
        public ?Money $fixed,
        public ?Money $override = null,
        public ?string $overrideReason = null,
        public ?CarbonImmutable $receivedAt = null,
        public ?Money $frozen = null,
    ) {}
}
