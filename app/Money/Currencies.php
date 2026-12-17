<?php

declare(strict_types=1);

namespace App\Money;

use InvalidArgumentException;
use NumberFormatter;
use ResourceBundle;
use RuntimeException;

final class Currencies
{
    /**
     * Codes ICU lists that are no currency to pay in: "no currency" and the code reserved for testing.
     */
    private const array NOT_CURRENCIES = ['XXX', 'XTS'];

    /** @var array<string, true>|null */
    private static ?array $known = null;

    /**
     * Whether the code is an ISO 4217 currency, as ICU lists them (the `intl` extension is already needed for the
     * fraction digits, so no package is added). Capitals only: "sek" and "SEK\n" are no code.
     */
    public static function exists(string $code): bool
    {
        return preg_match('/^[A-Z]{3}$/D', $code) === 1 && isset(self::known()[$code]) && ! in_array($code, self::NOT_CURRENCIES, true);
    }

    /**
     * @return array<string, true>
     */
    private static function known(): array
    {
        if (self::$known !== null) {
            return self::$known;
        }

        $currencies = ResourceBundle::create('en', 'ICUDATA-curr')?->get('Currencies');

        if (! $currencies instanceof ResourceBundle) {
            throw new RuntimeException('The ICU currency data is not available.');
        }

        $known = [];

        foreach ($currencies as $code => $_) {
            $known[(string) $code] = true;
        }

        return self::$known = $known;
    }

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
