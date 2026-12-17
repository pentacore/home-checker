<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the MCP server against requests another site's page makes in a browser, in front of its token check. Three
 * things are refused with a 403:
 *
 * - `Sec-Fetch-Site: cross-site` or `same-site`: the browser says another site, or a sibling subdomain, made the
 *   request. Browsers send this header only to trustworthy URLs (https, or localhost), so over plain http it is
 *   absent and cannot be the only check.
 * - An `Origin` header that names no allowed origin. Browsers send `Origin` with every cross-origin request, also
 *   over plain http. Allowed are the origin of the application URL (`app.url`) and the request's own origin when its
 *   host is a loopback name. The `Host` header alone proves nothing: a page that rebinds its own name to this
 *   server's address sends a `Host` and an `Origin` that agree with each other.
 * - HTTP method spoofing (`_method` in the body, or the `X-HTTP-Method-Override` header).
 *
 * Clients that send neither header (curl, test suites, MCP clients) pass; they still need a bearer token.
 *
 * It runs before the token is read, so the refusals are in the application's default language.
 */
final class RejectCrossSiteRequests
{
    /** @var list<string> */
    private const array REJECTED_SITES = ['cross-site', 'same-site'];

    /** @var list<string> */
    private const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /** @var array<string, int> */
    private const array DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    private const int SHOWN_ORIGIN_LENGTH = 120;

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->headers->get('Sec-Fetch-Site'), self::REJECTED_SITES, true)) {
            return response()->json(['message' => __('Cross-site requests are not allowed.')], 403);
        }

        $origin = $request->headers->get('Origin');

        if ($origin !== null && ! $this->isAllowedOrigin($request, $origin)) {
            return response()->json(['message' => __("The request's Origin (:origin) is not an allowed origin. The allowed origin is APP_URL.", [
                'origin' => $this->shownOrigin($origin),
            ])], 403);
        }

        if ($request->getMethod() !== $request->getRealMethod()) {
            return response()->json(['message' => __('HTTP method overrides are not accepted; send the real method.')], 403);
        }

        return $next($request);
    }

    /**
     * Whether the origin is the application URL's, or the request's own on a loopback host.
     *
     * A loopback name (`localhost`, a name under `.localhost`, `127.0.0.1`, `[::1]`) cannot be rebound to this server
     * by another site, so there the `Host` header may say what the own origin is; on any other host it may not.
     */
    private function isAllowedOrigin(Request $request, string $origin): bool
    {
        $origin = $this->normalized($origin);

        if ($origin === null) {
            return false;
        }

        if ($origin === $this->normalized((string) config('app.url'))) {
            return true;
        }

        return $this->isLoopback($request->getHost()) && $origin === $this->normalized($request->getSchemeAndHttpHost());
    }

    /**
     * The scheme, host and port of a URL, in lower case and without a default port, or null when it has no scheme and host. A path, as in an application URL of `https://host/app`, is dropped.
     */
    private function normalized(string $url): ?string
    {
        $parts = parse_url(mb_strtolower(mb_trim($url)));

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $port = $parts['port'] ?? null;
        $isDefaultPort = $port === null || $port === (self::DEFAULT_PORTS[$parts['scheme']] ?? null);

        return $parts['scheme'].'://'.$parts['host'].($isDefaultPort ? '' : ':'.$port);
    }

    private function isLoopback(string $host): bool
    {
        $host = mb_strtolower($host);

        return in_array($host, self::LOOPBACK_HOSTS, true) || str_ends_with($host, '.localhost');
    }

    /**
     * The `Origin` header as the refusal may repeat it: without control characters and cut to a readable length.
     */
    private function shownOrigin(string $origin): string
    {
        $printable = (string) preg_replace('/\p{C}+/u', '', mb_scrub($origin));

        return mb_strlen($printable) > self::SHOWN_ORIGIN_LENGTH
            ? mb_substr($printable, 0, self::SHOWN_ORIGIN_LENGTH).'…'
            : $printable;
    }
}
