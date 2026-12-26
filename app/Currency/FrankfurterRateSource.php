<?php

declare(strict_types=1);

namespace App\Currency;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * ECB reference rates through the public Frankfurter API. For a day without a fixing
 * the API answers with the latest earlier one and says which in `date`.
 */
final class FrankfurterRateSource implements RateSource
{
    private const string URL = 'https://api.frankfurter.dev/v1/';

    public function rate(string $from, string $to, CarbonInterface $date): RateQuote
    {
        $day = $date->toDateString();

        try {
            $response = Http::acceptJson()
                ->timeout(10)
                ->retry(3, 200, fn (Throwable $exception): bool => $this->isTransient($exception), throw: false)
                ->get(self::URL.$day, ['base' => $from, 'symbols' => $to]);
        } catch (ConnectionException) {
            throw RateUnavailable::for($from, $to, $day, 'the provider could not be reached', outage: true);
        }

        if (! $response->ok()) {
            throw RateUnavailable::for($from, $to, $day, sprintf('the provider answered %d', $response->status()), outage: $response->serverError());
        }

        return $this->parse($response, $from, $to, $day);
    }

    private function parse(Response $response, string $from, string $to, string $day): RateQuote
    {
        $body = $response->body();
        $data = json_decode($body, true);

        if (! is_array($data) || ! is_string($data['date'] ?? null) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['date']) !== 1) {
            throw RateUnavailable::for($from, $to, $day, 'the answer is malformed');
        }

        // Read the number as the digits the API wrote: decoding it into a float and back
        // would not keep them. The decoded array above only vouches that the body is the
        // JSON we expect and has this currency among its rates.
        $rates = $data['rates'] ?? null;

        $value = is_array($rates) ? ($rates[$to] ?? null) : null;

        if (! is_int($value) && ! is_float($value)) {
            throw RateUnavailable::for($from, $to, $day, 'the answer has no such rate');
        }

        $pattern = '/"rates"\s*:\s*\{[^{}]*"'.preg_quote($to, '/').'"\s*:\s*(\d+(?:\.\d+)?)\s*[,}]/';

        if (preg_match($pattern, $body, $matches) !== 1 || ! is_numeric($matches[1])) {
            throw RateUnavailable::for($from, $to, $day, 'the rate is not a plain decimal number');
        }

        $rate = bcadd($matches[1], '0.000000005', 8);

        if (bccomp($rate, '0', 8) <= 0) {
            throw RateUnavailable::for($from, $to, $day, 'the rate is not positive');
        }

        return new RateQuote($rate, CarbonImmutable::parse($data['date']));
    }

    /**
     * A dropped connection or a server error is worth another try; a 404 or 422 will not change.
     */
    private function isTransient(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        return $exception instanceof RequestException && $exception->response->serverError();
    }
}
