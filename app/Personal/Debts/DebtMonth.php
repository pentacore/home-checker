<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * One month of a projected debt.
 */
final readonly class DebtMonth
{
    /**
     * @param  int  $owedMinor  before the payment, without interest not yet paid; the bill of a card
     * @param  int  $interestMinor  what the month's payment covers or adds to the debt, 0 when not due; for a card what is
     *                              added after the payment, for the next bill
     * @param  int  $feeMinor  as the interest
     * @param  int  $plannedMinor  what is paid when nothing else is said
     * @param  int  $leftMinor  owed after the payment; for a card before the next bill's interest, fee and purchases
     */
    public function __construct(
        public CarbonImmutable $month,
        #[SensitiveParameter] public int $owedMinor,
        #[SensitiveParameter] public int $interestMinor,
        #[SensitiveParameter] public int $feeMinor,
        public bool $due,
        #[SensitiveParameter] public int $plannedMinor,
        #[SensitiveParameter] public int $paidMinor,
        #[SensitiveParameter] public int $leftMinor,
    ) {}
}
