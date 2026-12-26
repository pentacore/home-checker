<?php

declare(strict_types=1);

namespace App\Currency;

use App\Money\AmountTooLarge;
use App\Money\Currencies;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OverflowException;

/**
 * Converts money between currencies. A rate is units of the target currency per unit
 * of the source ("1 EUR = 11 SEK"). Rates are looked up for the requested day in
 * `exchange_rates` first and fetched from the RateSource only when missing; a stored
 * row is never changed, so a conversion made today stays reproducible.
 */
final readonly class CurrencyConverter
{
    private const int RATE_SCALE = 8;

    public function __construct(private RateSource $source) {}

    /**
     * @param  ?string  $overrideRate  A rate set by hand: used as given, never stored or looked up.
     *
     * @throws RateUnavailable when the source has no rate
     * @throws InvalidArgumentException for a malformed currency code or override rate
     * @throws AmountTooLarge when the converted amount does not fit in a 64-bit integer
     */
    public function convert(Money $original, string $to, CarbonInterface $date, ?string $overrideRate = null): Conversion
    {
        // Refuses a target that is no known currency before anything is looked up.
        Currencies::fractionDigits($to);
        $requested = CarbonImmutable::parse($date->toDateString());

        if ($original->currency === $to) {
            return new Conversion($original, $original, '1', $requested, overridden: false);
        }

        if ($overrideRate !== null) {
            $rate = $this->normalise($overrideRate);

            return new Conversion($original, $this->applyRate($original, $to, $rate), $rate, $requested, overridden: true);
        }

        [$rate, $rateDate] = $this->storedOrFetched($original->currency, $to, $requested);

        return new Conversion($original, $this->applyRate($original, $to, $rate), $rate, $rateDate, overridden: false);
    }

    /**
     * @return array{0: numeric-string, 1: CarbonImmutable}
     */
    private function storedOrFetched(string $from, string $to, CarbonImmutable $requested): array
    {
        $stored = $this->find($from, $to, $requested);

        if ($stored !== null) {
            return $stored;
        }

        $quote = $this->source->rate($from, $to, $requested);

        if (! $this->mayStore($quote, $requested)) {
            return [$this->normalise($quote->rate), $quote->sourceDate];
        }

        DB::table('exchange_rates')->insertOrIgnore([
            'date' => $requested->toDateString(),
            'base' => $from,
            'quote' => $to,
            'rate' => $this->normalise($quote->rate),
            'source_date' => $quote->sourceDate->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Read it back: if another request stored the day first, its row stands.
        return $this->find($from, $to, $requested)
            ?? throw new RateUnavailable('The exchange rate could not be stored.', $from, $to, $requested->toDateString());
    }

    /**
     * The rates to a currency that are stored for any of the days, in one query and without fetching any: each as `convert()`
     * gives it for nothing.
     *
     * @param  list<CarbonImmutable>  $days
     * @return array<string, array<string, Conversion>> by day (`Y-m-d`) and source currency
     */
    public function storedRates(string $to, array $days): array
    {
        $rows = DB::table('exchange_rates')
            ->whereIn('date', array_values(array_unique(array_map(fn (CarbonImmutable $day): string => $day->toDateString(), $days))))
            ->where('quote', $to)
            ->get(['date', 'base', 'rate', 'source_date']);
        $rates = [];

        foreach ($rows as $row) {
            $from = (string) $row->base;
            $rates[CarbonImmutable::parse((string) $row->date)->toDateString()][$from] = new Conversion(
                Money::zero($from),
                Money::zero($to),
                $this->normalise((string) $row->rate),
                CarbonImmutable::parse((string) $row->source_date),
                overridden: false,
            );
        }

        return $rates;
    }

    /**
     * An earlier fixing may stand in for a day that is over (a weekend, a holiday), but
     * not for today or the future: the ECB publishes around 16:00 CET, so the real rate
     * for that day may still come and a stored stand-in would freeze the wrong one.
     */
    private function mayStore(RateQuote $quote, CarbonImmutable $requested): bool
    {
        // Y-m-d strings order like dates.
        return $quote->sourceDate->toDateString() === $requested->toDateString()
            || $requested->toDateString() < CarbonImmutable::today('Europe/Berlin')->toDateString();
    }

    /**
     * @return array{0: numeric-string, 1: CarbonImmutable}|null
     */
    private function find(string $from, string $to, CarbonImmutable $requested): ?array
    {
        $row = DB::table('exchange_rates')
            ->where('date', $requested->toDateString())
            ->where('base', $from)
            ->where('quote', $to)
            ->first(['rate', 'source_date']);

        if ($row === null) {
            return null;
        }

        return [$this->normalise((string) $row->rate), CarbonImmutable::parse((string) $row->source_date)];
    }

    /**
     * An amount at a rate that is already known, with no lookup: what `convert` does once it has the rate. A caller
     * that converts many amounts of one currency asks for the rate once and applies it here.
     *
     * minor units differ per currency (EUR 2, JPY 0), so the rate between major units is
     * scaled by 10^(toDigits - fromDigits) before it multiplies the minor amount.
     *
     * @param  string  $rate  Units of `$to` per unit of the original, a positive decimal string (a `Conversion::$rate`).
     *
     * @throws InvalidArgumentException for a malformed currency code or rate
     * @throws AmountTooLarge when the converted amount does not fit in a 64-bit integer
     */
    public function applyRate(Money $original, string $to, string $rate): Money
    {
        $toDigits = Currencies::fractionDigits($to);
        $rate = $this->normalise($rate);
        $shift = $toDigits - Currencies::fractionDigits($original->currency);

        $scaled = match (true) {
            $shift > 0 => bcmul($rate, bcpow('10', (string) $shift, 0), self::RATE_SCALE),
            $shift < 0 => bcdiv($rate, bcpow('10', (string) -$shift, 0), self::RATE_SCALE - $shift),
            default => $rate,
        };

        try {
            return Money::of($original->multiplyBy($scaled)->minor, $to);
        } catch (OverflowException) {
            throw AmountTooLarge::inCurrency($to);
        }
    }

    /**
     * A positive decimal string at the precision the table keeps.
     *
     * @return numeric-string
     */
    private function normalise(string $rate): string
    {
        if (preg_match('/^\d+(?:\.\d+)?$/', $rate) !== 1 || ! is_numeric($rate)) {
            throw new InvalidArgumentException(sprintf('"%s" is not a positive decimal rate.', $rate));
        }

        $normalised = bcadd($rate, '0.000000005', self::RATE_SCALE);

        throw_if(bccomp($normalised, '0', self::RATE_SCALE) <= 0, InvalidArgumentException::class, sprintf('"%s" is not a positive decimal rate.', $rate));

        return $normalised;
    }
}
