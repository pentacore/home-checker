<?php

declare(strict_types=1);

namespace App\Http;

/**
 * The hosts a request may name in its `Host` header; any other is a 400.
 *
 * Links in mail (the password reset) are built from the request's host, which the client chooses. So only the host of
 * `APP_URL`, those listed in `TRUSTED_HOSTS` and the loopback names (the container's own health check) are answered.
 */
final class TrustedHosts
{
    /**
     * @param  string|null  $appUrl  the application URL
     * @param  string|null  $extra  the value of `TRUSTED_HOSTS`: host names or addresses without a port, separated by commas and taken literally
     * @return list<string> a regular expression for each host, as `TrustHosts` takes them
     */
    public static function patterns(?string $appUrl, ?string $extra): array
    {
        $hosts = [
            parse_url((string) $appUrl, PHP_URL_HOST),
            ...array_map(trim(...), explode(',', (string) $extra)),
            'localhost',
            '127.0.0.1',
        ];

        return array_values(array_map(
            fn (string $host): string => '^'.preg_quote($host).'$',
            array_filter($hosts, fn (mixed $host): bool => is_string($host) && $host !== ''),
        ));
    }
}
