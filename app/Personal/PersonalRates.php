<?php

declare(strict_types=1);

namespace App\Personal;

use App\Costs\LineConverter;
use App\Currency\Conversion;
use App\Currency\CurrencyConverter;
use App\Currency\RateUnavailable;
use App\Money\AmountTooLarge;
use App\Money\Money;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * The exchange rates of one calculation. Each is asked for once per currency and day and then kept, also when it cannot be
 * had: the source may take long to say so. A calculation of many months does not wait for a source that is out once for each
 * (`$stopsAtOutage`): after the first time nothing more is fetched. Before a lock is taken, `seal()` makes sure that nothing more is fetched.
 */
final class PersonalRates
{
    /** @var array<string, Conversion|null> */
    private array $rates = [];

    private bool $sealed = false;

    public function __construct(private readonly CurrencyConverter $converter, private readonly bool $stopsAtOutage = false) {}

    /**
     * From now on a rate that has not been asked for already is one that cannot be had.
     */
    public function seal(): void
    {
        $this->sealed = true;
    }

    /**
     * Reads the stored rates of many days at once, so that none of them is looked up by itself. One that is not stored is asked
     * for as ever.
     *
     * @param  list<CarbonImmutable>  $days
     */
    public function loadStored(#[SensitiveParameter] string $to, #[SensitiveParameter] array $days): void
    {
        foreach ($this->converter->storedRates($to, $days) as $day => $rates) {
            foreach ($rates as $from => $rate) {
                $this->rates[$from.$to.$day] = $rate;
            }
        }
    }

    /**
     * Whether an amount can only be counted in another currency at a rate: one in that currency already does not need it, and
     * nothing is nothing in every currency.
     */
    public static function isNeededFor(#[SensitiveParameter] Money $amount, #[SensitiveParameter] string $to): bool
    {
        return $amount->currency !== $to && ! $amount->isZero();
    }

    /**
     * What the amount counts in another currency at the rate of a day; null when it needs a rate that cannot be had.
     */
    public function count(#[SensitiveParameter] Money $amount, #[SensitiveParameter] string $to, CarbonImmutable $day): ?Money
    {
        return self::isNeededFor($amount, $to) ? $this->convert($amount, $to, $day)?->converted : Money::of($amount->minor, $to);
    }

    /**
     * What amounts count together in a currency at the rates of a day; null when one of them needs a rate that cannot be had.
     *
     * @param  array<int, Money|null>  $amounts  null for one there is nothing of
     */
    public function sum(#[SensitiveParameter] array $amounts, #[SensitiveParameter] string $to, CarbonImmutable $day): ?Money
    {
        $sum = Money::zero($to);

        foreach (array_filter($amounts) as $amount) {
            $counted = $this->count($amount, $to, $day);

            if (! $counted instanceof Money) {
                return null;
            }

            $sum = $sum->plus($counted);
        }

        return $sum;
    }

    /**
     * The amount in another currency at the rate of a day; null when there is no rate, or when it comes to more than a line
     * may count for (`LineConverter::MAX_BASE_MINOR`).
     */
    public function convert(#[SensitiveParameter] Money $amount, #[SensitiveParameter] string $to, CarbonImmutable $day): ?Conversion
    {
        $rate = $this->rate($amount->currency, $to, $day);

        if (! $rate instanceof Conversion) {
            return null;
        }

        try {
            $converted = $this->converter->applyRate($amount, $to, $rate->rate);
        } catch (AmountTooLarge) {
            return null;
        }

        return $converted->minor > LineConverter::MAX_BASE_MINOR ? null : new Conversion($amount, $converted, $rate->rate, $rate->rateDate, overridden: false);
    }

    private function rate(#[SensitiveParameter] string $from, #[SensitiveParameter] string $to, CarbonImmutable $day): ?Conversion
    {
        $key = $from.$to.$day->toDateString();

        if (! $this->sealed && ! array_key_exists($key, $this->rates)) {
            try {
                // Nothing converted: only the rate is wanted, and zero is never too large.
                $this->rates[$key] = $this->converter->convert(Money::zero($from), $to, $day);
            } catch (RateUnavailable $rateUnavailable) {
                $this->rates[$key] = null;

                if ($this->stopsAtOutage && $rateUnavailable->outage) {
                    $this->seal();
                }
            }
        }

        return $this->rates[$key] ?? null;
    }
}
