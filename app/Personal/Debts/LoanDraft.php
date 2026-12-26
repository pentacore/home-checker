<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Money\Money;
use SensitiveParameter;

/**
 * One of the loans of a collected debt as it is first entered. The month it starts in is given beside it.
 */
final readonly class LoanDraft
{
    /**
     * @param  Money  $balance  what is owed before the payment of its first month, in the currency of the debt
     * @param  string  $percent  the yearly interest, a decimal string
     * @param  int  $minimumMinor  the least that is paid on it each month, with the interest in it; 0 for none
     * @param  bool  $cameWithMove  whether it was a debt of its own before, which moves in with it
     * @param  bool  $isNew  whether it was taken in its first month, and not only followed from then; never when it came with a move
     */
    public function __construct(
        #[SensitiveParameter] public string $name,
        #[SensitiveParameter] public Money $balance,
        #[SensitiveParameter] public string $percent,
        #[SensitiveParameter] public int $minimumMinor,
        public bool $cameWithMove = false,
        public bool $isNew = false,
    ) {}
}
