<?php

declare(strict_types=1);

namespace App\Auth;

use App\Http\RouteAccess;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/**
 * The page someone was on the way to when they were asked to sign in or to confirm their password. A page that their role
 * closes is forgotten, so that they land on the home page and not on a refusal: it was asked for before it was known who
 * they are, or before their role changed.
 */
final class IntendedPage
{
    /** Where the framework keeps it (`Redirector::guest()`). */
    private const string KEY = 'url.intended';

    /**
     * Listens to every sign-in: password, passkey and two-factor challenge.
     */
    public function handle(Login $event): void
    {
        if ($event->user instanceof User && request()->hasSession()) {
            self::forgetIfClosed(request()->session(), $event->user);
        }
    }

    /**
     * For an address that nobody asked for: the browser did, on Back to a page of someone who has signed out.
     */
    public static function forget(Session $session): void
    {
        $session->forget(self::KEY);
    }

    public static function forgetIfClosed(Session $session, User $user): void
    {
        $url = $session->get(self::KEY);

        if (! $user->isManager() && is_string($url) && ! self::isOpenToContributors($url)) {
            $session->forget(self::KEY);
        }
    }

    private static function isOpenToContributors(string $url): bool
    {
        $request = Request::create($url);
        // Not `match()`, which would bind this address to the route of the request that is being answered.
        $route = array_find(Route::getRoutes()->get('GET'), fn (RoutingRoute $route): bool => $route->matches($request));

        return RouteAccess::isOpenToContributors($route?->getName());
    }
}
