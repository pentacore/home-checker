<?php

declare(strict_types=1);

namespace App\Households;

/**
 * What a member may do: a manager runs the household, a contributor only sees what concerns them.
 */
enum MemberRole: string
{
    case Manager = 'manager';
    case Contributor = 'contributor';
}
