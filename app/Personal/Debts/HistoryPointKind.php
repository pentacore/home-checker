<?php

declare(strict_types=1);

namespace App\Personal\Debts;

/**
 * How a point on the line of all debts is known. `Between` has a debt that is on the straight line from an older balance to
 * the next one, which counts as a figure here. `Partial` lacks a debt that was there, and is the only one drawn dotted.
 * `Coming` is the forecast.
 */
enum HistoryPointKind: string
{
    case Known = 'known';
    case Between = 'between';
    case Partial = 'partial';
    case Coming = 'coming';
}
