<?php

declare(strict_types=1);

use App\Money\Currencies;

it('knows the ISO 4217 currencies', function (string $code): void {
    expect(Currencies::exists($code))->toBeTrue();
})->with(['SEK', 'EUR', 'USD', 'JPY', 'KWD', 'NOK', 'GBP']);

it('does not know a code that is no currency', function (string $code): void {
    expect(Currencies::exists($code))->toBeFalse();
})->with([
    'unassigned' => 'XYZ',
    'crypto' => 'BTC',
    'no currency' => 'XXX',
    'testing' => 'XTS',
    'lowercase' => 'sek',
    'too short' => 'SE',
    'too long' => 'SEKK',
    'with a newline' => "SEK\n",
    'empty' => '',
]);

it('keeps the fraction digits of the currencies it knows', function (): void {
    expect(Currencies::fractionDigits('SEK'))->toBe(2)
        ->and(Currencies::fractionDigits('JPY'))->toBe(0)
        ->and(Currencies::fractionDigits('KWD'))->toBe(3);
});
