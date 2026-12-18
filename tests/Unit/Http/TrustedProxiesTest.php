<?php

declare(strict_types=1);

use App\Http\TrustedProxies;

it('trusts nobody unless a proxy is named', function (?string $value): void {
    expect(TrustedProxies::parse($value))->toBeNull();
})->with([
    'unset' => [null],
    'empty' => [''],
    'blank' => ['  '],
    'only separators' => [' , ,'],
]);

it('trusts every proxy for a star', function (string $value): void {
    expect(TrustedProxies::parse($value))->toBe(trim($value));
})->with(['one star' => ['*'], 'two stars' => ['**'], 'padded' => [' * ']]);

it('splits a list of addresses and ranges', function (): void {
    expect(TrustedProxies::parse('10.0.0.1, 172.16.0.0/12,,fd00::/8 '))->toBe(['10.0.0.1', '172.16.0.0/12', 'fd00::/8']);
});
