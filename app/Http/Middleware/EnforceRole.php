<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\IntendedPage;
use App\Http\RouteAccess;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a contributor every route that `RouteAccess::CONTRIBUTOR` does not name, one without a name included. Managers
 * and guests pass: what a guest may see is the authentication's to decide.
 *
 * It runs after authentication and before route bindings, form requests and abilities (bootstrap/app.php), so the answer
 * is the same 403 whether or not the path names something that exists and whatever the body holds.
 */
final class EnforceRole
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // In the language of the person: SetLocale runs before this middleware.
        abort_if(
            $user instanceof User && ! $user->isManager() && ! RouteAccess::isOpenToContributors($request->route()?->getName()),
            403,
            __('This part of the app is only for managers.'),
        );

        // So that the confirmation of the password never leads to a page that is closed to them.
        if ($user instanceof User && $request->hasSession()) {
            IntendedPage::forgetIfClosed($request->session(), $user);
        }

        return $next($request);
    }
}
