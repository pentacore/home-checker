<?php

declare(strict_types=1);

use App\Http\TrustedHosts;

/**
 * Whether a host is answered, matched the way Symfony matches the patterns in `Request::getHost()`.
 */
function isAnswered(string $host, ?string $appUrl, ?string $extra): bool
{
    return array_any(TrustedHosts::patterns($appUrl, $extra), fn (string $pattern): bool => preg_match('{'.$pattern.'}i', $host) === 1);
}

it('answers the host of the application url and the loopback names', function (string $host): void {
    expect(isAnswered($host, 'https://home.example.com:8443', null))->toBeTrue();
})->with(['home.example.com', 'localhost', '127.0.0.1']);

it('answers no other host unless one is named', function (?string $extra): void {
    expect(isAnswered('second.example.com', 'https://home.example.com', $extra))->toBeFalse();
})->with([
    'unset' => [null],
    'empty' => [''],
    'only separators' => [' , ,'],
    'another host' => ['third.example.com'],
]);

it('answers every named host as well as that of the application url', function (string $host): void {
    expect(isAnswered($host, 'http://192.168.1.10:8080', 'second.example.com, server.tailnet.ts.net,,'))->toBeTrue();
})->with(['192.168.1.10', 'second.example.com', 'server.tailnet.ts.net']);

it('takes a named host literally', function (string $host): void {
    expect(isAnswered($host, 'https://home.example.com', 'second.example.com'))->toBeFalse();
})->with([
    'a subdomain' => ['evil.second.example.com'],
    'a longer name' => ['second.example.com.evil.example'],
    'a dot as any character' => ['secondxexample.com'],
]);

it('does not read a star as every host', function (): void {
    expect(isAnswered('evil.example', 'https://home.example.com', '*'))->toBeFalse();
});

it('keeps working without an application url host', function (): void {
    expect(TrustedHosts::patterns('not a url', null))->toBe(['^localhost$', '^127\.0\.0\.1$']);
});
