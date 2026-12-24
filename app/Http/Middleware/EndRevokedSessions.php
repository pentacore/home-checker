<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\SignInStamp;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs a session out, and empties it, when it is from before the person's sessions were revoked, or when the person it
 * names can no longer sign in. The request goes on as a guest's, so a page leads to the login and the API answers 401.
 *
 * It runs before authentication (bootstrap/app.php). A request without a session, that of a token say, passes.
 */
final class EndRevokedSessions
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');

        if ($request->hasSession()) {
            $user = $guard->user();
            $ended = $user instanceof User
                ? SignInStamp::isRevoked($request->session(), $user)
                : $request->session()->has($guard->getName());

            if ($ended) {
                // This device only: `logout` would also end the remember cookies of the sign-ins since.
                $guard->logoutCurrentDevice();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }

        return $next($request);
    }
}
