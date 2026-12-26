<?php

declare(strict_types=1);

namespace App\Personal;

use App\Money\Money;
use SensitiveParameter;

/**
 * A month of someone who shares their whole page, as the reader may see it: `month` holds nothing that is not for them. Only
 * `SharedExpenses` makes one.
 *
 * `includesExpenses` is false when the owner has not said yes to that, and what is left is then before anything of the kind.
 * `hidesLedger` is true for a contributor who gets the ledger as one figure, `ledger`; null when the month was closed before it counted.
 */
final readonly class SharedMonth
{
    public function __construct(
        public PersonalMonthView $month,
        public bool $includesExpenses,
        public bool $hidesLedger = false,
        #[SensitiveParameter] public ?Money $ledger = null,
    ) {}
}
