<?php

declare(strict_types=1);

namespace App\Api;

use App\Http\Middleware\SetLocale;
use App\Mcp\ApiDispatcher;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The named rate limiters of the API and the MCP server.
 *
 * - `api` (`throttle:api` on every `/api/v1` route and on `/mcp`): `homechecker.api.requests_per_minute` requests a
 *   minute per personal access token, else per signed-in member (the first-party session), else per address. The
 *   API request an MCP tool call makes in process is marked by `ApiDispatcher` and not counted again, because the
 *   `/mcp` request that carries the call was counted under the same key: a tool call counts once, and the API and the
 *   MCP server share one count. The mark is a request attribute, which no client can set.
 * - `invoice-imports` (on the upload route, so also on its MCP tool, whose in-process request passes the route's own
 *   middleware): `invoices.uploads_per_minute` upload requests a minute per member, whatever token or session they use.
 *
 * A refusal is a 429 `{message}` in the member's language, with `Retry-After`.
 */
final class RateLimits
{
    public static function register(): void
    {
        RateLimiter::for('api', function (Request $request): Limit {
            if ($request->attributes->get(ApiDispatcher::COUNTED_BY_MCP) === true) {
                return Limit::none();
            }

            return Limit::perMinute(config()->integer('homechecker.api.requests_per_minute'))
                ->by(self::clientKey($request))
                ->response(self::refusal('Too many requests. Wait a moment and try again.'));
        });

        RateLimiter::for('invoice-imports', function (Request $request): Limit {
            $user = $request->user();

            return Limit::perMinute(config()->integer('invoices.uploads_per_minute'))
                ->by($user instanceof User ? 'user:'.$user->id : 'ip:'.$request->ip())
                ->response(self::refusal('Too many invoice uploads. Wait a moment and try again.'));
        });
    }

    /**
     * The token, else the member, else the address.
     */
    private static function clientKey(Request $request): string
    {
        // A first-party session carries Sanctum's transient token, which is no personal access token (as in RequireAbility).
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            return 'token:'.$token->getKey();
        }

        $user = $request->user();

        return $user instanceof User ? 'user:'.$user->id : 'ip:'.$request->ip();
    }

    /**
     * The 429 answer, in the language of the member: the limiter runs before the locale of the request is set.
     *
     * @return callable(Request, array<string, int|string>): JsonResponse
     */
    private static function refusal(string $message): callable
    {
        return static function (Request $request, array $headers) use ($message): JsonResponse {
            $user = $request->user();

            return response()->json(
                ['message' => __($message, [], SetLocale::of($user instanceof User ? $user : null))],
                429,
                $headers,
            );
        };
    }
}
