<?php

declare(strict_types=1);

namespace App\Utilities;

/**
 * The kind of a utility cost item: its amount is estimated from past readings instead of being a fixed price.
 */
enum UtilityKind: string
{
    /** Electricity: the bill is read as a cost, there is no unit to track. */
    case Electricity = 'electricity';

    /** A metered supply such as water: readings carry a unit, for example m³. */
    case Metered = 'metered';
}
