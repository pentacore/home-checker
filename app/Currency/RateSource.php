<?php

declare(strict_types=1);

namespace App\Currency;

use Carbon\CarbonInterface;

interface RateSource
{
    /**
     * The rate for 1 unit of $from in $to on $date, or the closest earlier day the
     * provider publishes (weekends, holidays).
     *
     * @throws RateUnavailable when the provider has no rate to give
     */
    public function rate(string $from, string $to, CarbonInterface $date): RateQuote;
}
