<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Api\TokenAbility;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request through only when its token carries the ability, as in `ability:read`.
 * A first-party session user has Sanctum's transient token, which allows everything. A
 * personal access token must list that ability explicitly: the `*` wildcard (Sanctum's
 * default for a token made without abilities) and unknown abilities grant nothing.
 */
class RequireAbility
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $ability = TokenAbility::from($ability);

        $user = $request->user();
        $token = $user?->currentAccessToken();

        // Not a personal access token: the transient token of a first-party session, which
        // allows everything, and no token at all, which allows nothing.
        $allowed = $token instanceof PersonalAccessToken
            ? in_array($ability->value, $token->abilities ?? [], true)
            : $user?->tokenCan($ability->value) === true;

        // In the language of the token's user: SetLocale runs before this middleware (bootstrap/app.php).
        abort_unless($allowed, 403, __('This token does not have the ":ability" ability.', ['ability' => $ability->value]));

        return $next($request);
    }
}
