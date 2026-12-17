<?php

declare(strict_types=1);

namespace App\Costs;

use App\Currency\CurrencyConverter;
use App\Currency\RateUnavailable;
use App\Money\AmountTooLarge;

/**
 * Converts the amount a line counts into the household's base currency, at the rate of the line's day.
 *
 * A rate typed by hand (`rate_overridden`) is used as it stands, however often the line is recalculated: only `withRate()`
 * with null gives the line back to the day's rate. When no rate can be had the line is left unconverted (`base_minor`
 * null) and the month stays usable: closing a month is what insists on every line being converted.
 */
final readonly class LineConverter
{
    /**
     * The most a line may count for in the base currency, in minor units: what the requests let a line be typed as, so
     * that a rate cannot make a line count for more than that, and the lines of a month add up far below a bigint.
     */
    public const int MAX_BASE_MINOR = 1_000_000_000_000;

    public function __construct(private CurrencyConverter $converter) {}

    /**
     * Sets the rate of the line by hand, or hands it back to the day's rate with null, and converts the line. The line
     * is not saved.
     *
     * @param  string|null  $rate  Units of the base currency per unit of the line's currency, a positive decimal string; null clears a rate typed by hand.
     */
    public function withRate(CostMonthLine $line, ?string $rate): void
    {
        $line->rate_overridden = $rate !== null;
        $line->rate = $rate;

        $this->convert($line);
    }

    /**
     * Sets `base_minor`, `rate` and `rate_date` of the line from what it counts now, in the base currency of the
     * household of its month. The line is not saved.
     *
     * @throws AmountTooLarge when the line would count for more than `MAX_BASE_MINOR` in the base currency
     */
    public function convert(CostMonthLine $line): void
    {
        $baseCurrency = $line->month->household->base_currency;
        $effective = $line->effective();

        if ($effective->currency === $baseCurrency) {
            $line->base_minor = $effective->minor;
            $line->rate = null;
            $line->rate_date = null;
            $line->rate_overridden = false;

            return;
        }

        try {
            $conversion = $this->converter->convert($effective, $baseCurrency, $line->occurred_on, $line->rate_overridden ? $line->rate : null);
        } catch (RateUnavailable) {
            $line->base_minor = null;
            $line->rate = null;
            $line->rate_date = null;

            return;
        }

        throw_if($conversion->converted->minor > self::MAX_BASE_MINOR, AmountTooLarge::inCurrency($baseCurrency));

        $line->base_minor = $conversion->converted->minor;
        $line->rate = $conversion->rate;
        $line->rate_date = $conversion->rateDate;
    }
}
