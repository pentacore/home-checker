<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Money\Money;

/**
 * What one party owes another, netted over every entry between them, in the base currency. The amount is above zero:
 * `creditor` is the one who is owed. `entries` is how many entries make it up, in either direction.
 */
final readonly class Balance
{
    public function __construct(
        public Party $creditor,
        public Party $debtor,
        public Money $amount,
        public int $entries,
    ) {}
}
