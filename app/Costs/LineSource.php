<?php

declare(strict_types=1);

namespace App\Costs;

/**
 * Where a month's line comes from: the cost rules, a one-off line added by hand, the one-off import of the sheet, or
 * an imported invoice.
 */
enum LineSource: string
{
    case Rule = 'rule';
    case Manual = 'manual';
    case Sheet = 'sheet';
    case Import = 'import';
}
