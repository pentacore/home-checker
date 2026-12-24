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

    /**
     * What the person transfers as far as it is known without calculating the month, in the order `MonthSplitter` has:
     * the override, else the frozen amount, else the fixed one. Null for a share that has to be calculated.
     */
    public function known(): ?Money
    {
        return $this->override ?? $this->frozen ?? ($this->kind === ContributionKind::Fixed ? $this->fixed : null);
    }
}
