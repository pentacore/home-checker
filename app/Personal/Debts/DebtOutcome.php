<?php

declare(strict_types=1);

namespace App\Personal\Debts;

/**
 * Where a debt ends with the payments as they are. `Settles` and `Grows` are for a card with new purchases every month,
 * which never stays at zero. `Moved` is for a debt that became part of another one, whatever it owed then.
 */
enum DebtOutcome: string
{
    case PaidOff = 'paid_off';
    case Never = 'never';
    case Settles = 'settles';
    case Grows = 'grows';
    case Moved = 'moved';
}
