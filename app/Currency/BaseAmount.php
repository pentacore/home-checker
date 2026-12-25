<?php

declare(strict_types=1);

namespace App\Currency;

use App\Money\AmountTooLarge;
use App\Money\Money;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * What an amount someone paid counts in the base currency of their household, and how it got there. `rate` and `rateDate`
 * are null for an amount in the base currency itself, and `overridden` says that the rate was typed by hand.
 */
final readonly class BaseAmount
{
    public function __construct(
        #[SensitiveParameter] public int $minor,
        #[SensitiveParameter] public ?string $rate,
        public ?CarbonImmutable $rateDate,
        public bool $overridden,
    ) {}

    /**
     * At the rate of the day it was paid, or the latest one there is for a day ahead. The rate may be fetched, so call it
     * before anything is locked.
     *
     * @param  ?string  $rate  A rate typed by hand; null for that of the day.
     *
     * @throws RateUnavailable when no rate can be had
     * @throws InvalidArgumentException when the rate is not a positive decimal, or is given for an amount in the base currency
     * @throws AmountTooLarge when the converted amount does not fit in a 64-bit integer
     */
    public static function of(#[SensitiveParameter] Money $total, string $base, CarbonImmutable $day, #[SensitiveParameter] ?string $rate): self
    {
        if ($total->currency === $base) {
            throw_if($rate !== null, InvalidArgumentException::class, 'A rate is not for an amount in the base currency.');

            return new self($total->minor, null, null, false);
        }

        $conversion = resolve(CurrencyConverter::class)->convert($total, $base, $day, $rate);

        return new self($conversion->converted->minor, $conversion->rate, $conversion->rateDate, $conversion->overridden);
    }
}
