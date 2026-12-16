<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the application locale from the signed-in user, or the configured default for guests and
 * for a stored value that is not a supported locale. The default comes from `app.default_locale`,
 * because `app.locale` is overwritten by every setLocale() call.
 */
class SetLocale
{
    /**
     * The locales the application has translations for.
     *
     * @var list<string>
     */
    public const array SUPPORTED = ['sv', 'en'];

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->user()?->locale;

        App::setLocale(
            is_string($locale) && in_array($locale, self::SUPPORTED, true)
                ? $locale
                : config()->string('app.default_locale'),
        );

        return $next($request);
    }
}
