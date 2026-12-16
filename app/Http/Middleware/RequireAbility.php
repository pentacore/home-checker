<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Api\TokenAbility;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request through only when its token carries the ability, as in `ability:read`.
 * A first-party session user has Sanctum's transient token, which allows everything; a
 * personal access token must carry exactly that ability.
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

        abort_unless(
            $request->user()?->tokenCan($ability->value),
            403,
            sprintf('This token does not have the "%s" ability.', $ability->value),
        );

        return $next($request);
    }
}
