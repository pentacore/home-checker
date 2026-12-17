<?php

declare(strict_types=1);

namespace App\Statistics;

/**
 * How an item stands between two closed months: `new` and `ended` are present in only the later and the earlier of them,
 * the others are in both and their base amount rose, fell or did not move.
 */
enum ChangeStatus: string
{
    case Increased = 'increased';
    case Decreased = 'decreased';
    case New = 'new';
    case Ended = 'ended';
    case Unchanged = 'unchanged';
}
