<?php

declare(strict_types=1);

namespace App\Utilities\Events;

use App\Utilities\UtilityReading;

/**
 * A utility reading was created or replaced: the month it is for now plans with it.
 */
final readonly class UtilityReadingSaved
{
    public function __construct(public UtilityReading $reading) {}
}
