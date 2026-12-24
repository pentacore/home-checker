<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds the browser hardening headers to every response of the application (web pages, the API, `/mcp`), without
 * replacing a header the response set itself (the invoice PDF sets its own `Content-Security-Policy`).
 *
 * - `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN` (the review page frames the PDF from the same
 *   origin) and `Referrer-Policy: strict-origin-when-cross-origin`.
 * - On a one-time link (`member-links.*`), whose address is a secret, `Referrer-Policy: no-referrer`: refusals too, which is
 *   why it is set here and not by the page.
 * - `Permissions-Policy` turns off the camera, the microphone and geolocation, which nothing uses; WebAuthn (passkeys)
 *   is not named, so it keeps its default of this origin.
 * - `Strict-Transport-Security` only on a request that came in over https, so a local http setup is never pinned.
 *
 * No `Content-Security-Policy` is set: the Vite dev server and Inertia's inline page data would need exceptions that
 * weaken it to little. A proxy in front of the application may add one, and should add HSTS for its own domain.
 */
final class AddSecurityHeaders
{
    /** @var array<string, string> */
    private const array HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'SAMEORIGIN',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
    ];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = self::HEADERS;

        if ($request->routeIs('member-links.*')) {
            $headers['Referrer-Policy'] = 'no-referrer';
        }

        if ($request->isSecure()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000';
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
