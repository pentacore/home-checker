<?php

declare(strict_types=1);

use App\Currency\FrankfurterRateSource;
use App\Currency\RateUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * @return array<int, string>
 */
function quote(string $from = 'EUR', string $to = 'SEK', string $date = '2026-12-04'): array
{
    $quote = (new FrankfurterRateSource)->rate($from, $to, CarbonImmutable::parse($date));

    return [$quote->rate, $quote->sourceDate->toDateString()];
}

it('asks Frankfurter for the pair on the date and reads the rate as written', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-04","rates":{"SEK":11.2785}}')]);

    expect(quote())->toBe(['11.27850000', '2026-12-04']);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://api.frankfurter.dev/v1/2026-12-04?base=EUR&symbols=SEK');
});

it('keeps all the digits of a long rate without a float round trip', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-04","rates":{"SEK":11.123456789012345}}')]);

    expect(quote())->toBe(['11.12345679', '2026-12-04']);
});

it('reads an integer rate', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-04","rates":{"JPY":160}}')]);

    expect(quote('EUR', 'JPY'))->toBe(['160.00000000', '2026-12-04']);
});

it('reports the date the provider answered for', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-04","rates":{"SEK":11.0}}')]);

    expect(quote('EUR', 'SEK', '2026-12-05'))->toBe(['11.00000000', '2026-12-04']);
});

it('throws RateUnavailable when the provider has no rate', function (string $name, Closure $response): void {
    Http::fake(['api.frankfurter.dev/*' => $response()]);

    expect(fn (): array => quote())->toThrow(RateUnavailable::class);
})->with([
    'not found' => ['404', fn () => Http::response('{"message":"not found"}', 404)],
    'unprocessable' => ['422', fn () => Http::response('{"message":"bad"}', 422)],
    'no rates' => ['empty rates', fn () => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-04","rates":{}}')],
    'other currency' => ['other', fn () => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-04","rates":{"NOK":11.5}}')],
    'no date' => ['no date', fn () => Http::response('{"amount":1.0,"base":"EUR","rates":{"SEK":11.5}}')],
    'bad date' => ['bad date', fn () => Http::response('{"amount":1.0,"base":"EUR","date":"soon","rates":{"SEK":11.5}}')],
    'string rate' => ['string', fn () => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-04","rates":{"SEK":"11.5"}}')],
    'zero rate' => ['zero', fn () => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-04","rates":{"SEK":0}}')],
    'exponent' => ['exponent', fn () => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-04","rates":{"SEK":1.1e1}}')],
    'not json' => ['html', fn () => Http::response('<html>Bad gateway</html>')],
    'json list' => ['list', fn () => Http::response('[1,2,3]')],
]);

it('retries a server error and a dropped connection', function (): void {
    Sleep::fake();
    Http::fake(['api.frankfurter.dev/*' => Http::sequence()
        ->pushStatus(500)
        ->pushFailedConnection()
        ->push('{"amount":1.0,"base":"EUR","date":"2026-12-04","rates":{"SEK":11.0}}'),
    ]);

    expect(quote())->toBe(['11.00000000', '2026-12-04']);

    Http::assertSentCount(3);
});

it('throws RateUnavailable when the provider keeps failing', function (): void {
    Sleep::fake();
    Http::fake(['api.frankfurter.dev/*' => Http::response('oops', 503)]);

    expect(fn (): array => quote())->toThrow(RateUnavailable::class);

    Http::assertSentCount(3);
});

it('throws RateUnavailable when the connection fails', function (): void {
    Sleep::fake();
    Http::fake(['api.frankfurter.dev/*' => fn (): never => throw new ConnectionException('timeout')]);

    expect(fn (): array => quote())->toThrow(RateUnavailable::class);
});

it('does not retry an answer of not found', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"message":"not found"}', 404)]);

    expect(fn (): array => quote())->toThrow(RateUnavailable::class);

    Http::assertSentCount(1);
});
