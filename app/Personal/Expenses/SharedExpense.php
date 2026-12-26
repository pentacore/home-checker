<?php

declare(strict_types=1);

namespace App\Personal\Expenses;

use App\Ledger\MemberEntry;
use App\Money\Money;
use App\Personal\Debts\PersonalDebt;
use SensitiveParameter;

/**
 * An expense of the ledger that a person paid or has a share of, as it stands among their own. `share` is what they hold of it and
 * `total` what it came to, both in the household's base currency; the total is null for a reader who did not pay it. `card` is
 * the person's card that paid it. `counts` is false when its month was opened before the ledger counted: it is then in no figure.
 */
final readonly class SharedExpense
{
    public function __construct(
        public MemberEntry $entry,
        #[SensitiveParameter] public Money $share,
        #[SensitiveParameter] public ?Money $total,
        #[SensitiveParameter] public ?PersonalDebt $card,
        public bool $counts = true,
    ) {}
}
