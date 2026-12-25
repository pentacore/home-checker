<?php

declare(strict_types=1);

namespace App\Personal;

use App\Money\Money;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * What a personal payment costs and how often it is paid, from the first month paid at that price.
 */
final readonly class PaymentPrice
{
    public CarbonImmutable $from;

    public function __construct(
        CarbonImmutable $from,
        #[SensitiveParameter] public Money $amount,
        public PaymentInterval $interval,
    ) {
        $this->from = $from->startOfMonth();
    }
}
