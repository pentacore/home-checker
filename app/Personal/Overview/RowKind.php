<?php

declare(strict_types=1);

namespace App\Personal\Overview;

/**
 * What a row stands for. `Household` is the whole of the household's part, when its costs are not known or not to be seen, and
 * `Adjustment` what the shares of the costs and the part itself differ by. `Ledger` is the person's shares of the entries that the
 * reader may not see, together.
 */
enum RowKind: string
{
    case Category = 'category';
    case Uncategorised = 'uncategorised';
    case Household = 'household';
    case Adjustment = 'adjustment';
    case Ledger = 'ledger';

    /**
     * Where the row stands, whatever its amount: rows with the same place are sorted by it.
     */
    public function place(): int
    {
        return match ($this) {
            self::Category, self::Household, self::Ledger => 0,
            self::Uncategorised => 1,
            self::Adjustment => 2,
        };
    }
}
