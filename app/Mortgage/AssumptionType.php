<?php

declare(strict_types=1);

namespace App\Mortgage;

/**
 * The kinds of what-if a scenario can hold: a new rate (or a change of it), a new monthly amortisation, a lump sum paid
 * off a part, and the value of the home.
 */
enum AssumptionType: string
{
    case RateChange = 'rate_change';
    case AmortisationChange = 'amortisation_change';
    case LumpSum = 'lump_sum';
    case Valuation = 'valuation';
}
