<?php

declare(strict_types=1);

namespace App\Mortgage;

/**
 * How the interest rate of a mortgage part is set: `fixed` for a bound period that ends on a date, `variable` when the bank
 * may change it.
 */
enum RateType: string
{
    case Fixed = 'fixed';
    case Variable = 'variable';
}
