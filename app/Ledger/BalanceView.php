<?php

declare(strict_types=1);

namespace App\Ledger;

/**
 * A balance as the API shows it: with the names of its parties.
 */
final readonly class BalanceView
{
    public function __construct(
        public Balance $balance,
        public PartyNames $names,
    ) {}
}
