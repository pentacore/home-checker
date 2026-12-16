<?php

declare(strict_types=1);

namespace App\Currency;

use Carbon\CarbonImmutable;

/**
 * What a rate source answers: the rate as a decimal string and the day it belongs to.
 */
final readonly class RateQuote
{
    public function __construct(
        public string $rate,
        public CarbonImmutable $sourceDate,
    ) {}
}
