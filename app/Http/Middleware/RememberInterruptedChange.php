<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Remembers that a change led to the page that asks for the password instead of being made, so that the page it came from
 * can say so on the way back (`pull`). It stands in front of `RequirePassword`.
 */
final class RememberInterruptedChange
{
    private const string KEY = 'members.change_interrupted';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethodSafe() && $response instanceof RedirectResponse && $response->getTargetUrl() === route('password.confirm')) {
            $request->session()->put(self::KEY, true);
        }

        return $response;
    }

    /**
     * Whether a change was interrupted since this was last asked.
     */
    public static function pull(Request $request): bool
    {
        return $request->session()->pull(self::KEY) === true;
    }
}
