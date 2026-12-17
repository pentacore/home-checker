<?php

declare(strict_types=1);

namespace App\Money;

use RuntimeException;

/**
 * An amount that, converted at the rate it was given, is more than the application keeps (or more than a 64-bit
 * integer can hold). The message says so in the language of the caller; the API answers with it as a 422.
 */
final class AmountTooLarge extends RuntimeException
{
    public static function inCurrency(string $currency): self
    {
        return new self(__('The amount is too large once converted to :currency.', ['currency' => $currency]));
    }
}
