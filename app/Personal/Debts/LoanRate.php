<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * The yearly interest in percent (a decimal string) and the minimum of one of several loans that are paid together, from a
 * month on.
 */
final readonly class LoanRate
{
    public CarbonImmutable $from;

    /**
     * @param  int  $minimumMinor  the least that is paid on the loan each month, with the interest in it; 0 for none
     */
    public function __construct(
        CarbonImmutable $from,
        #[SensitiveParameter] public string $percent,
        #[SensitiveParameter] public int $minimumMinor,
    ) {
        $this->from = $from->startOfMonth();
    }
}
