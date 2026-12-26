<?php

declare(strict_types=1);

use App\Currency\Conversion;
use App\Currency\CurrencyConverter;
use App\Currency\FrankfurterRateSource;
use App\Currency\RateQuote;
use App\Currency\RateSource;
use App\Currency\RateUnavailable;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * A Frankfurter answer as the API writes it: the rate is a bare JSON number.
 */
function frankfurterBody(string $base, string $quote, string $rate, string $date): string
{
    return sprintf('{"amount":1.0,"base":"%s","date":"%s","rates":{"%s":%s}}', $base, $date, $quote, $rate);
}

function converter(): CurrencyConverter
{
    return resolve(CurrencyConverter::class);
}

it('converts at the fetched rate for the date and stores it', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response(frankfurterBody('EUR', 'SEK', '11.00000000', '2026-12-04'))]);

    $conversion = converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-04'));

    expect($conversion->original->equals(Money::of(1000, 'EUR')))->toBeTrue()
        ->and($conversion->converted->equals(Money::of(11000, 'SEK')))->toBeTrue()
        ->and($conversion->rate)->toBe('11.00000000')
        ->and($conversion->rateDate->toDateString())->toBe('2026-12-04')
        ->and($conversion->overridden)->toBeFalse()
        ->and(DB::table('exchange_rates')->count())->toBe(1);

    $row = DB::table('exchange_rates')->first();

    expect($row->date)->toBe('2026-12-04')
        ->and($row->base)->toBe('EUR')
        ->and($row->quote)->toBe('SEK')
        ->and($row->rate)->toBe('11.00000000')
        ->and($row->source_date)->toBe('2026-12-04');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.frankfurter.dev/v1/2026-12-04?base=EUR&symbols=SEK');
});

it('uses an override rate without any lookup and records that it was overridden', function (): void {
    Http::fake();

    $conversion = converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-04'), '10.5');

    expect($conversion->converted->equals(Money::of(10500, 'SEK')))->toBeTrue()
        ->and($conversion->rate)->toBe('10.50000000')
        ->and($conversion->rateDate->toDateString())->toBe('2026-12-04')
        ->and($conversion->overridden)->toBeTrue()
        ->and(DB::table('exchange_rates')->count())->toBe(0);

    Http::assertNothingSent();
});

it('ignores a stored rate when an override is given and leaves the stored row alone', function (): void {
    Http::fake();
    DB::table('exchange_rates')->insert(['date' => '2026-12-04', 'base' => 'EUR', 'quote' => 'SEK', 'rate' => '11.00000000', 'source_date' => '2026-12-04']);

    $conversion = converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-04'), '10.5');

    expect($conversion->converted->minor)->toBe(10500)
        ->and($conversion->overridden)->toBeTrue()
        ->and(DB::table('exchange_rates')->value('rate'))->toBe('11.00000000');

    Http::assertNothingSent();
});

it('reports the earlier date the source used for a weekend', function (): void {
    // 2026-12-05 is a Saturday, the ECB published its rate on Friday 2026-12-04.
    Http::fake(['api.frankfurter.dev/*' => Http::response(frankfurterBody('EUR', 'SEK', '11.0', '2026-12-04'))]);

    $conversion = converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-05'));

    expect($conversion->rateDate->toDateString())->toBe('2026-12-04')
        ->and($conversion->overridden)->toBeFalse();

    $row = DB::table('exchange_rates')->first();

    expect($row->date)->toBe('2026-12-05')
        ->and($row->source_date)->toBe('2026-12-04');

    // The Saturday is now answered from the table, with the Friday still reported.
    $again = converter()->convert(Money::of(2000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-05'));

    expect($again->rateDate->toDateString())->toBe('2026-12-04')
        ->and($again->converted->minor)->toBe(22000);

    Http::assertSentCount(1);
});

it('does not store an earlier rate for today because the ECB may not have published yet', function (): void {
    // Monday morning in Berlin: the fixing for the day comes around 16:00 CET.
    Date::setTestNow(CarbonImmutable::parse('2026-12-07 08:00:00', 'Europe/Berlin'));
    Http::fake(['api.frankfurter.dev/*' => Http::sequence()
        ->push(frankfurterBody('EUR', 'SEK', '11.0', '2026-12-04'))
        ->push(frankfurterBody('EUR', 'SEK', '11.5', '2026-12-07')),
    ]);

    $first = converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-07'));

    expect($first->converted->minor)->toBe(11000)
        ->and($first->rateDate->toDateString())->toBe('2026-12-04')
        ->and($first->overridden)->toBeFalse()
        ->and(DB::table('exchange_rates')->count())->toBe(0);

    $second = converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-07'));

    expect($second->converted->minor)->toBe(11500)
        ->and($second->rateDate->toDateString())->toBe('2026-12-07')
        ->and(DB::table('exchange_rates')->count())->toBe(1);

    Http::assertSentCount(2);
});

it('fetches again for today until the source has a rate for the day', function (): void {
    Date::setTestNow(CarbonImmutable::parse('2026-12-07 08:00:00', 'Europe/Berlin'));
    Http::fake(['api.frankfurter.dev/*' => Http::response(frankfurterBody('EUR', 'SEK', '11.0', '2026-12-04'))]);

    converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-07'));
    converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-07'));

    expect(DB::table('exchange_rates')->count())->toBe(0);

    Http::assertSentCount(2);
});

it('converts a future date at the latest rate without storing it', function (): void {
    Date::setTestNow(CarbonImmutable::parse('2026-12-07 08:00:00', 'Europe/Berlin'));
    Http::fake(['api.frankfurter.dev/*' => Http::response(frankfurterBody('EUR', 'SEK', '11.0', '2026-12-04'))]);

    $first = converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2027-01-15'));
    $second = converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2027-01-15'));

    expect($first->converted->minor)->toBe(11000)
        ->and($first->rateDate->toDateString())->toBe('2026-12-04')
        ->and($second->converted->minor)->toBe(11000)
        ->and(DB::table('exchange_rates')->count())->toBe(0);

    Http::assertSentCount(2);
});

it('stores a weekend rate once the weekend is in the past', function (): void {
    // Saturday 2026-12-05 is over on Monday morning in Berlin.
    Date::setTestNow(CarbonImmutable::parse('2026-12-07 08:00:00', 'Europe/Berlin'));
    Http::fake(['api.frankfurter.dev/*' => Http::response(frankfurterBody('EUR', 'SEK', '11.0', '2026-12-04'))]);

    converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-05'));
    $second = converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-05'));

    $row = DB::table('exchange_rates')->first();

    expect($row->date)->toBe('2026-12-05')
        ->and($row->source_date)->toBe('2026-12-04')
        ->and($second->rateDate->toDateString())->toBe('2026-12-04');

    Http::assertSentCount(1);
});

it('stores the rate for today when the source reports today', function (): void {
    Date::setTestNow(CarbonImmutable::parse('2026-12-07 17:00:00', 'Europe/Berlin'));
    Http::fake(['api.frankfurter.dev/*' => Http::response(frankfurterBody('EUR', 'SEK', '11.2', '2026-12-07'))]);

    converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-07'));
    $second = converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-07'));

    expect($second->converted->minor)->toBe(11200)
        ->and(DB::table('exchange_rates')->value('date'))->toBe('2026-12-07')
        ->and(DB::table('exchange_rates')->value('source_date'))->toBe('2026-12-07');

    Http::assertSentCount(1);
});

it('makes one request for the same pair and day', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response(frankfurterBody('EUR', 'SEK', '11.0', '2026-12-04'))]);

    converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-04'));
    $second = converter()->convert(Money::of(2500, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-04 15:30:00'));

    expect($second->converted->minor)->toBe(27500)
        ->and($second->rate)->toBe('11.00000000');

    Http::assertSentCount(1);
});

it('looks up each day and each direction separately', function (): void {
    Http::fake([
        'api.frankfurter.dev/v1/2026-12-03*' => Http::response(frankfurterBody('EUR', 'SEK', '11.0', '2026-12-03')),
        'api.frankfurter.dev/v1/2026-12-04?base=EUR*' => Http::response(frankfurterBody('EUR', 'SEK', '12.0', '2026-12-04')),
        'api.frankfurter.dev/v1/2026-12-04?base=SEK*' => Http::response(frankfurterBody('SEK', 'EUR', '0.08', '2026-12-04')),
    ]);

    $first = converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-03'));
    $second = converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-04'));
    $back = converter()->convert(Money::of(10000, 'SEK'), 'EUR', CarbonImmutable::parse('2026-12-04'));

    expect($first->converted->minor)->toBe(11000)
        ->and($second->converted->minor)->toBe(12000)
        ->and($back->converted->minor)->toBe(800)
        ->and(DB::table('exchange_rates')->count())->toBe(3);

    Http::assertSentCount(3);
});

it('never changes a stored rate', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response(frankfurterBody('EUR', 'SEK', '12.0', '2026-12-04'))]);
    DB::table('exchange_rates')->insert(['date' => '2026-12-04', 'base' => 'EUR', 'quote' => 'SEK', 'rate' => '11.00000000', 'source_date' => '2026-12-04']);

    $conversion = converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-04'));

    expect($conversion->converted->minor)->toBe(11000)
        ->and($conversion->rate)->toBe('11.00000000')
        ->and(DB::table('exchange_rates')->value('rate'))->toBe('11.00000000');

    Http::assertNothingSent();
});

it('keeps the stored rate when another process stored one during the fetch', function (): void {
    $source = new class implements RateSource
    {
        public function rate(string $from, string $to, CarbonInterface $date): RateQuote
        {
            // A competing request wins the race to store the rate for this day.
            DB::table('exchange_rates')->insert(['date' => '2026-12-04', 'base' => 'EUR', 'quote' => 'SEK', 'rate' => '11.00000000', 'source_date' => '2026-12-04']);

            return new RateQuote('12.00000000', CarbonImmutable::parse('2026-12-04'));
        }
    };

    $conversion = new CurrencyConverter($source)->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-04'));

    expect($conversion->converted->minor)->toBe(11000)
        ->and($conversion->rate)->toBe('11.00000000')
        ->and(DB::table('exchange_rates')->count())->toBe(1)
        ->and(DB::table('exchange_rates')->value('rate'))->toBe('11.00000000');
});

it('returns the original amount for the same currency without any lookup', function (): void {
    Http::fake();

    $conversion = converter()->convert(Money::of(1234, 'SEK'), 'SEK', CarbonImmutable::parse('2026-12-04'), '9.99');

    expect($conversion->converted->equals(Money::of(1234, 'SEK')))->toBeTrue()
        ->and($conversion->rate)->toBe('1')
        ->and($conversion->rateDate->toDateString())->toBe('2026-12-04')
        ->and($conversion->overridden)->toBeFalse()
        ->and(DB::table('exchange_rates')->count())->toBe(0);

    Http::assertNothingSent();
});

it('accounts for the minor unit scale of both currencies', function (): void {
    Http::fake([
        'api.frankfurter.dev/v1/2026-12-04?base=EUR*' => Http::response(frankfurterBody('EUR', 'JPY', '160.0', '2026-12-04')),
        'api.frankfurter.dev/v1/2026-12-04?base=JPY*' => Http::response(frankfurterBody('JPY', 'EUR', '0.00625', '2026-12-04')),
    ]);

    // 10,00 EUR is 1000 cents and 160 yen per euro makes 1600 yen, which has no minor unit.
    $toYen = converter()->convert(Money::of(1000, 'EUR'), 'JPY', CarbonImmutable::parse('2026-12-04'));
    // 16 000 yen at 0.00625 euro per yen is 100,00 EUR, so 10 000 cents.
    $toEuro = converter()->convert(Money::of(16000, 'JPY'), 'EUR', CarbonImmutable::parse('2026-12-04'));

    expect($toYen->converted->equals(Money::of(1600, 'JPY')))->toBeTrue()
        ->and($toYen->rate)->toBe('160.00000000')
        ->and($toEuro->converted->equals(Money::of(10000, 'EUR')))->toBeTrue();
});

it('applies the scale to an override rate too', function (): void {
    $conversion = converter()->convert(Money::of(1000, 'EUR'), 'JPY', CarbonImmutable::parse('2026-12-04'), '150');

    expect($conversion->converted->equals(Money::of(1500, 'JPY')))->toBeTrue();
});

it('rounds the converted amount half up to the target minor unit', function (): void {
    // 5 öre at 0.1 is 0.5 öre, which rounds up; 4 at 0.1 is 0.4, which rounds down.
    $up = converter()->convert(Money::of(5, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-04'), '0.1');
    $down = converter()->convert(Money::of(4, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-04'), '0.1');
    $negative = converter()->convert(Money::of(-5, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-04'), '0.1');

    expect($up->converted->minor)->toBe(1)
        ->and($down->converted->minor)->toBe(0)
        ->and($negative->converted->minor)->toBe(-1);
});

it('rejects an override rate that is not a positive decimal string', function (string $rate): void {
    Http::fake();

    expect(fn (): Conversion => converter()->convert(Money::of(1000, 'EUR'), 'SEK', CarbonImmutable::parse('2026-12-04'), $rate))
        ->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
})->with(['', 'abc', '0', '0.0', '-1', '1e3', '1,5', ' 2', '0.000000001']);

it('rejects a target currency that is not a currency code', function (): void {
    expect(fn (): Conversion => converter()->convert(Money::of(1000, 'EUR'), 'sek', CarbonImmutable::parse('2026-12-04')))
        ->toThrow(InvalidArgumentException::class);
});

it('lets the failure of the rate source propagate and stores nothing', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"message":"not found"}', 404)]);

    expect(fn (): Conversion => converter()->convert(Money::of(1000, 'EUR'), 'XXQ', CarbonImmutable::parse('2026-12-04')))
        ->toThrow(RateUnavailable::class)
        ->and(DB::table('exchange_rates')->count())->toBe(0);
});

it('binds the rate source to the Frankfurter implementation', function (): void {
    expect(resolve(RateSource::class))->toBeInstanceOf(FrankfurterRateSource::class);
});

it('reads the stored rates of many days in one query, and fetches none', function (): void {
    Http::fake();
    $row = ['base' => 'EUR', 'quote' => 'SEK', 'rate' => '11.00000000', 'date' => '2026-12-06', 'source_date' => '2026-12-04'];
    DB::table('exchange_rates')->insert([$row, [...$row, 'quote' => 'USD'], [...$row, 'date' => '2026-12-07']]);
    DB::enableQueryLog();

    $rates = converter()->storedRates('SEK', array_map(CarbonImmutable::parse(...), ['2026-12-06', '2026-12-08']));

    expect(DB::getQueryLog())->toHaveCount(1)
        ->and(array_map(array_keys(...), $rates))->toBe(['2026-12-06' => ['EUR']])
        ->and($rates['2026-12-06']['EUR'])->toEqual(converter()->convert(Money::zero('EUR'), 'SEK', CarbonImmutable::parse('2026-12-06')));
    Http::assertNothingSent();
});
