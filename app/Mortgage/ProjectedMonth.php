<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One month of one part in a projection: the balance at its start, what was paid off at the start of the month in a lump
 * sum, the interest on what was left, the amortisation, and the balance at its end.
 * `balanceEnd = balanceStart - lumpSum - amortisation`, always.
 *
 * `rate` is the percent in force, four decimals. `actual` is true when the interest and the amortisation are the bank's
 * figures, not calculated.
 */
final readonly class ProjectedMonth
{
    public function __construct(
        public CarbonImmutable $month,
        public int $partId,
        public Money $balanceStart,
        public Money $lumpSum,
        public Money $interest,
        public Money $amortisation,
        public Money $balanceEnd,
        public string $rate,
        public bool $actual,
    ) {}
}
