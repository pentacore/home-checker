<?php

declare(strict_types=1);

namespace App\Http\Resources\Statistics;

use App\Http\Resources\MoneyResource;
use App\Money\Money;

/**
 * Turns the whole minor units the statistics count in into amounts of the household's base currency.
 */
trait FormatsAmounts
{
    private function money(int $minor, string $currency): MoneyResource
    {
        return MoneyResource::make(Money::of($minor, $currency));
    }

    private function optionalMoney(?int $minor, string $currency): ?MoneyResource
    {
        return $minor === null ? null : $this->money($minor, $currency);
    }
}
