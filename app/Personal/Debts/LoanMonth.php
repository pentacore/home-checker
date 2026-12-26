<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * One month of one of several loans that are paid together, in which it owes something.
 */
final readonly class LoanMonth
{
    /**
     * @param  int  $owedMinor  before the payment, without the month's interest
     * @param  int  $paidMinor  the loan's share of the payment
     * @param  int  $leftMinor  owed after the payment, with the interest that it did not cover
     */
    public function __construct(
        public CarbonImmutable $month,
        #[SensitiveParameter] public int $owedMinor,
        #[SensitiveParameter] public int $interestMinor,
        #[SensitiveParameter] public int $paidMinor,
        #[SensitiveParameter] public int $leftMinor,
    ) {}
}
