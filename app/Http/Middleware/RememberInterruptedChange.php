<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Symfony\Component\HttpFoundation\Response;

/**
 * Remembers that a change led to the page that asks for the password instead of being made, so that the page it came from
 * can say so on the way back (`pull`). It stands in front of `RequirePassword`.
 *
 * It is remembered for some minutes only: someone who leaves the page that asks, and comes to the first page another way
 * much later, is not told of a change they have long forgotten.
 */
final class RememberInterruptedChange
{
    private const string KEY = 'members.change_interrupted_at';

    private const int MINUTES = 5;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethodSafe() && $response instanceof RedirectResponse && $response->getTargetUrl() === route('password.confirm')) {
            $request->session()->put(self::KEY, Date::now()->getTimestamp());
        }

        return $response;
    }

    /**
     * Whether a change was interrupted in the last minutes, and since this was last asked.
     */
    public static function pull(Request $request): bool
    {
        $interrupted = $request->session()->pull(self::KEY);

        return is_int($interrupted) && $interrupted >= Date::now()->subMinutes(self::MINUTES)->getTimestamp();
    }
}
