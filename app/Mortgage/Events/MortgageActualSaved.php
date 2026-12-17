<?php

declare(strict_types=1);

namespace App\Mortgage\Events;

use App\Mortgage\MortgageActual;

/**
 * The bank's figures for a part and a month were saved, new or replaced: the projection from that month on has changed.
 */
final readonly class MortgageActualSaved
{
    public function __construct(public MortgageActual $actual) {}
}
