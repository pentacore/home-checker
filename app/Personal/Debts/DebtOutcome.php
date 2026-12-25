<?php

declare(strict_types=1);

namespace App\Personal\Debts;

/**
 * Where a debt ends with the payments as they are. `Settles` and `Grows` are for a card with new purchases every month,
 * which never stays at zero.
 */
enum DebtOutcome
{
    case PaidOff;
    case Never;
    case Settles;
    case Grows;
}
