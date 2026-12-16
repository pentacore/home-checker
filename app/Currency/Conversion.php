<?php

declare(strict_types=1);

namespace App\Currency;

use App\Money\Money;
use Carbon\CarbonImmutable;

/**
 * The result of converting an amount. `rate` is units of the target currency per unit
 * of the original, as a decimal string. `rateDate` is the day the rate belongs to (the
 * Friday for a Saturday), or the requested day when the rate was set by hand or no
 * conversion was needed.
 */
final readonly class Conversion
{
    public function __construct(
        public Money $original,
        public Money $converted,
        public string $rate,
        public CarbonImmutable $rateDate,
        public bool $overridden,
    ) {}
}
