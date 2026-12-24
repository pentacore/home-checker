<?php

declare(strict_types=1);

namespace App\Costs;

/**
 * How a member who does not pay the bills contributes to them: a share of the costs, a fixed amount, or not at all.
 */
enum ContributionKind: string
{
    case Share = 'share';
    case Fixed = 'fixed';
    case None = 'none';
}
