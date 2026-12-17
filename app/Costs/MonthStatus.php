<?php

declare(strict_types=1);

namespace App\Costs;

/**
 * Where a month is in its life. `Planned` is only ever computed from the rules and never stored; a stored month is
 * `Open` (its lines are made and amounts are entered) or `Closed` (frozen).
 */
enum MonthStatus: string
{
    case Planned = 'planned';
    case Open = 'open';
    case Closed = 'closed';
}
