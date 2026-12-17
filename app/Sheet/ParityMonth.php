<?php

declare(strict_types=1);

namespace App\Sheet;

use App\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One imported month set against the sheet: what the sheet said and what the app counts and calculates.
 *
 * `appTotal` is the shared amount of the month, its cost less what comes from savings, which is what the sheet's
 * total adds up. `appCalculatedTransfer` is what the app would have asked the partner to transfer; the sheet's amount
 * is kept as an override where they differ (`overridden`). `explanation` is the reason of that override, or what is
 * unexplained about the totals when `unexplained` is set.
 */
final readonly class ParityMonth
{
    public function __construct(
        public CarbonImmutable $month,
        public Money $sheetTotal,
        public Money $appTotal,
        public Money $sheetTransfer,
        public Money $appCalculatedTransfer,
        public bool $overridden,
        public ?string $explanation,
        public bool $unexplained,
    ) {}
}
