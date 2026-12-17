<?php

declare(strict_types=1);

namespace App\Statistics;

/**
 * A closed month as MonthCloser froze it: the shared total and the calculated transfer, and the transfer set by hand with
 * its reason, when there is one. `key` is the month as `YYYY-MM`.
 */
final readonly class ClosedMonth
{
    public function __construct(
        public int $id,
        public string $key,
        public int $payerId,
        public int $partnerId,
        public ?int $sharedMinor,
        public ?int $calculatedTransferMinor,
        public ?int $overrideMinor,
        public ?string $overrideReason,
    ) {}
}
