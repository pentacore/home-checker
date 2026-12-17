<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a request whose query string, form or JSON body holds text that is not valid UTF-8, with a 422.
 *
 * PostgreSQL refuses such bytes in a text value (SQLSTATE 22021), so a name, a filter or a search that carried them
 * would be a 500 wherever it reaches a query, and Laravel's `string` rule accepts them. Checking once for every request
 * is safer than remembering a rule on each field. Keys are checked as well as values, however deep. The text of an
 * uploaded file is not input and is left alone. Global, like `StripNullBytes`: it covers the web pages, the API, `/mcp`
 * and the API request of each MCP tool call.
 */
final class RejectInvalidUtf8
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::isValid($request->all()), 422, $this->message());

        return $next($request);
    }

    /**
     * The refusal in both languages, Swedish first. The middleware is the first of the global stack, before the user (and with
     * them the locale) is known, so it cannot answer in the caller's language: both are said rather than a guess.
     */
    private function message(): string
    {
        $key = 'The request contains text that is not valid UTF-8.';

        return trans($key, [], 'sv').' / '.trans($key, [], 'en');
    }

    /**
     * Whether every key and string in the value is valid UTF-8.
     */
    private static function isValid(mixed $value): bool
    {
        if (is_string($value)) {
            return mb_check_encoding($value, 'UTF-8');
        }

        if (! is_array($value)) {
            return true;
        }

        foreach ($value as $key => $item) {
            if (is_string($key) && ! mb_check_encoding($key, 'UTF-8')) {
                return false;
            }

            if (! self::isValid($item)) {
                return false;
            }
        }

        return true;
    }
}
