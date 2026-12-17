<?php

declare(strict_types=1);

namespace App\Costs\Events;

use App\Households\Household;
use Carbon\CarbonImmutable;

/**
 * A recurring cost rule of the household changed: the months from `fromMonth` on, the first day of a month, may plan differently.
 */
final readonly class CostRulesChanged
{
    public function __construct(public Household $household, public CarbonImmutable $fromMonth) {}
}
