<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\IntendedPage;
use App\Auth\SignInMark;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives the browser the mark of the sign-in it has after the request (`SignInMark`), for as long as it is open.
 */
final class SendSignInMark
{
    /** Set by `resources/js/lib/signedOutPages.ts` when it asks for a page again. */
    public const string ASKED_AGAIN = 'asked_again';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $mark = SignInMark::of($request);

        // Only a mark the browser does not have: an answer to the person before that arrives late must not bring theirs back.
        if ($request->cookie(SignInMark::COOKIE) !== $mark) {
            $response->headers->setCookie(Cookie::create(
                SignInMark::COOKIE,
                $mark,
                path: config('session.path'),
                domain: config('session.domain'),
                secure: config('session.secure'),
                httpOnly: false,
                sameSite: config('session.same_site'),
            ));
        }

        // The next to sign in is not sent to the page the one before was on.
        if ($request->hasCookie(self::ASKED_AGAIN)) {
            IntendedPage::forget($request->session());
            $response->headers->clearCookie(self::ASKED_AGAIN);
        }

        return $response;
    }
}
