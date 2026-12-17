<?php

declare(strict_types=1);

namespace App\Mortgage;

use Carbon\CarbonImmutable;

/**
 * What the bank reported for a part in a month, in minor units of the household's base currency: it replaces the
 * calculated interest and amortisation of that month, and the balance carries on from it.
 */
final readonly class ProjectedActual
{
    public function __construct(
        public int $partId,
        public CarbonImmutable $month,
        public int $interestMinor,
        public int $amortisationMinor,
    ) {}
}
