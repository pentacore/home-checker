<?php

declare(strict_types=1);

namespace App\Ledger;

/**
 * How the total of an expense is divided between its parties.
 */
enum SplitMode: string
{
    /** Evenly, the remainder going to the earlier parties. */
    case Equal = 'equal';

    /** By an amount for each party, which must add up to the total. */
    case Amounts = 'amounts';

    /** By a percentage for each party, which must add up to exactly 100. */
    case Percentages = 'percentages';
}
