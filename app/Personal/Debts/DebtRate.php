<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * The yearly interest in percent (a decimal string) and the fee per payment of a debt, from a month on.
 */
final readonly class DebtRate
{
    public CarbonImmutable $from;

    public function __construct(
        CarbonImmutable $from,
        #[SensitiveParameter] public string $percent,
        #[SensitiveParameter] public int $feeMinor,
    ) {
        $this->from = $from->startOfMonth();
    }
}
