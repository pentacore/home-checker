<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Reads the `TRUSTED_PROXIES` setting: the reverse proxies whose `X-Forwarded-*` headers the application believes.
 *
 * Behind a proxy that ends TLS, the request reaches the container as plain HTTP from the proxy's address. Without trusting
 * that proxy, `isSecure()` is false (no HSTS header, `http://` URLs) and every client shares the proxy's IP for rate
 * limiting. Trusting a client-reachable address lets anyone spoof those headers, so the default is to trust nobody.
 */
final class TrustedProxies
{
    /**
     * A comma-separated list of addresses and CIDR ranges, or `*` (every proxy), as the value of `TRUSTED_PROXIES`.
     *
     * @return list<string>|string|null null when nothing is set: no proxy is trusted
     */
    public static function parse(?string $value): array|string|null
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if ($value === '*' || $value === '**') {
            return $value;
        }

        $addresses = array_values(array_filter(array_map(trim(...), explode(',', $value)), fn (string $address): bool => $address !== ''));

        return $addresses === [] ? null : $addresses;
    }
}
