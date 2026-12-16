<?php

declare(strict_types=1);

namespace App\Money;

use InvalidArgumentException;
use NumberFormatter;

final class Currencies
{
    /**
     * Number of minor-unit digits of an ISO 4217 currency (SEK 2, JPY 0, KWD 3), from ICU.
     * ICU answers 2 for a code it does not know.
     */
    public static function fractionDigits(string $code): int
    {
        if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" is not a three letter uppercase currency code.', $code));
        }

        $formatter = new NumberFormatter('en@currency='.$code, NumberFormatter::CURRENCY);

        return $formatter->getAttribute(NumberFormatter::FRACTION_DIGITS);
    }
}
