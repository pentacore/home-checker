<?php

declare(strict_types=1);

use App\Auth\SignInMark;
use App\Categories\Exceptions\CategoryRefused;
use App\Costs\Exceptions\MonthAlreadyExists;
use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Costs\Exceptions\MonthCannotClose;
use App\Costs\Exceptions\MonthInFuture;
use App\Costs\Exceptions\MonthIsClosed;
use App\Costs\Exceptions\MonthIsOpen;
use App\Costs\Exceptions\MonthNotOpened;
use App\Currency\RateUnavailable;
use App\Households\Exceptions\ContributionRefused;
use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\EndRevokedSessions;
use App\Http\Middleware\EnforceRole;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RejectInvalidUtf8;
use App\Http\Middleware\RequireAbility;
use App\Http\Middleware\SendSignInMark;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\StripNullBytes;
use App\Http\TrustedHosts;
use App\Http\TrustedProxies;
use App\Invoices\Exceptions\CannotConfirm;
use App\Invoices\Exceptions\DailyLimitReached;
use App\Ledger\Exceptions\InvalidLedgerEntry;
use App\Money\AmountTooLarge;
use App\Personal\Exceptions\PersonalChangeRefused;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Env;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', SignInMark::COOKIE, SendSignInMark::ASKED_AGAIN]);

        // Behind a reverse proxy that ends TLS, the proxies named in `TRUSTED_PROXIES` (a real environment variable: this runs
        // before the config is loaded) say which scheme and client address a request had, and nothing else: the forwarded host,
        // port and prefix stay untrusted, so a client cannot choose the host that password reset links are built from. Unset,
        // no proxy is trusted.
        $trustedProxies = Env::get('TRUSTED_PROXIES');
        $trustedProxies = TrustedProxies::parse(is_string($trustedProxies) ? $trustedProxies : null);

        if ($trustedProxies !== null) {
            $middleware->trustProxies(at: $trustedProxies, headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        }

        // The Host header is the client's too, and links in mail (the password reset) are built from it: only the host of
        // `APP_URL` and those in `TRUSTED_HOSTS` are answered, and localhost and 127.0.0.1 for the container's own health check.
        // Any other Host is a 400.
        // The framework skips this in the `local` environment and in the test suites.
        $middleware->trustHosts(
            at: fn (): array => TrustedHosts::patterns((string) config('app.url'), (string) config('app.trusted_hosts')),
            subdomains: false,
        );

        // A first-party browser session (cookies and CSRF) calls the API as itself; every
        // other client sends a personal access token as a bearer token.
        $middleware->statefulApi();

        $middleware->alias(['ability' => RequireAbility::class]);

        // Global, so it covers the web pages, the API, `/mcp` and the API request of every MCP tool call, and in front of
        // TrimStrings so that it sees clean text.
        $middleware->prepend(StripNullBytes::class);
        // Also global: text that is not UTF-8 is refused with a 422 before any rule or query sees it (PostgreSQL would answer 500).
        $middleware->prepend(RejectInvalidUtf8::class);
        // Global too: the hardening headers on every response, a response's own headers kept.
        $middleware->append(AddSecurityHeaders::class);

        // Route binding runs before an unlisted route middleware, so a 404 from a `{member}`, `{group}`, `{item}` or
        // `{version}` binding would be in the default locale, and would come before the 403 of a token without the ability and tell
        // that token which ids exist. Authentication is earlier in the list, so the user is known by then. The role is checked
        // before the ability: a contributor is refused in the same words whatever the token carries and the path names.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: SetLocale::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnforceRole::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: RequireAbility::class);

        // Before authentication, which would let the user of an ended session through to the page.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: EndRevokedSessions::class);
        $middleware->api(append: [EndRevokedSessions::class]);

        $middleware->web(append: [
            EndRevokedSessions::class,
            SendSignInMark::class,
            HandleAppearance::class,
            SetLocale::class,
            EnforceRole::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*', 'mcp') || $request->expectsJson(),
        );

        // A refused personal change is an expected answer, and its stack trace runs through the calls that carry someone's
        // private payments: it is not logged.
        $exceptions->dontReport(PersonalChangeRefused::class);

        // The API and MCP answer a missing record with one plain message: the default text names the model class.
        $exceptions->render(function (ModelNotFoundException|NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*', 'mcp')) {
                return response()->json(['message' => __('Not found.')], 404);
            }
        });

        // A month that cannot be planned says what the household lacks, a ledger entry that is not valid and a personal change
        // or one of the categories that is refused say why, an amount too large to count says so, and an exchange rate that
        // cannot be had is a service that is not there: all answer in the caller's language, as `{"message": ...}`, with `errors` when a field is wrong. The rate source's own reason stays in
        // the exception, for the logs.
        $exceptions->render(function (MonthCannotBePlanned|InvalidLedgerEntry|AmountTooLarge|PersonalChangeRefused|CategoryRefused $e, Request $request) {
            if ($request->is('api/*', 'mcp')) {
                return response()->json([
                    'message' => $e->getMessage(),
                    ...($e instanceof MonthCannotBePlanned && $e->errors !== [] ? ['errors' => $e->errors] : []),
                    ...(($e instanceof PersonalChangeRefused || $e instanceof CategoryRefused) && $e->field !== null ? ['errors' => [$e->field => [$e->getMessage()]]] : []),
                ], 422);
            }
        });

        // A month that cannot be closed yet names the lines that stand in the way, as `errors.lines` when there are any.
        $exceptions->render(function (MonthCannotClose $e, Request $request) {
            if ($request->is('api/*', 'mcp')) {
                return response()->json([
                    'message' => $e->getMessage(),
                    ...($e->lines === [] ? [] : ['errors' => ['lines' => $e->lines]]),
                ], 422);
            }
        });

        // A month is opened once and only when it has begun, a closed month is frozen until it is reopened, a month that
        // is only planned has nothing to change, and an open month is not reopened: 409 for each of these, and a
        // validation error on `month` for the one that has not begun.
        $exceptions->render(function (MonthAlreadyExists|MonthIsClosed|MonthNotOpened|MonthIsOpen $e, Request $request) {
            if ($request->is('api/*', 'mcp')) {
                return response()->json(['message' => $e->getMessage()], 409);
            }
        });

        $exceptions->render(function (MonthInFuture $e, Request $request) {
            if ($request->is('api/*', 'mcp')) {
                return response()->json(['message' => $e->getMessage(), 'errors' => ['month' => [$e->getMessage()]]], 422);
            }
        });

        // A contribution or a payer that cannot be changed as asked: 409 for a closed month or a received transfer, 422 for an
        // income that is missing (as `errors.income`) or a member who is deactivated.
        $exceptions->render(function (ContributionRefused $e, Request $request) {
            if ($request->is('api/*', 'mcp')) {
                return response()->json([
                    'message' => $e->getMessage(),
                    ...($e->errors === [] ? [] : ['errors' => $e->errors]),
                ], $e->status);
            }
        });

        // An invoice that cannot be confirmed as asked says why: 409 for its state, its month, a repeat or a line that is taken,
        // 422 with the field when the decision names something that is not so.
        $exceptions->render(function (CannotConfirm $e, Request $request) {
            if ($request->is('api/*', 'mcp')) {
                return response()->json([
                    'message' => $e->getMessage(),
                    ...($e->errors === [] ? [] : ['errors' => $e->errors]),
                ], $e->status);
            }
        });

        // A household that has taken in its invoice files of the last 24 hours: 429, and when a file fits again.
        $exceptions->render(function (DailyLimitReached $e, Request $request) {
            if ($request->is('api/*', 'mcp')) {
                return response()->json(['message' => $e->getMessage()], 429, ['Retry-After' => (string) $e->retryAfterSeconds]);
            }
        });

        $exceptions->render(function (RateUnavailable $e, Request $request) {
            if ($request->is('api/*', 'mcp')) {
                return response()->json(['message' => __('No exchange rate from :from to :to is available right now. Try again later.', [
                    'from' => $e->from ?? '?',
                    'to' => $e->to ?? '?',
                ])], 503);
            }
        });

        // Validation rejects a duplicate first; this is the race where a second request wins the unique index.
        $exceptions->render(function (UniqueConstraintViolationException $e, Request $request) {
            if ($request->is('api/*', 'mcp')) {
                return response()->json(['message' => __('This entry already exists.')], 409);
            }
        });

        // What is left of a race after the lock order (DECISIONS.md, "Lock order"): a deadlock (40P01) or a serialization
        // failure (40001) rolled back the transaction of the write, so the client must look at the state before it sends the
        // request again: a few endpoints refresh the open months after that transaction has committed, so their write may
        // have stood. Any other database error stays a 500.
        $exceptions->render(function (QueryException|DeadlockException $e, Request $request) {
            $concurrent = $e instanceof DeadlockException || in_array((string) $e->getCode(), ['40001', '40P01'], true);

            if ($concurrent && $request->is('api/*', 'mcp')) {
                return response()->json(['message' => __('The request conflicted with another change; check the current state before trying again.')], 409);
            }
        });
    })->create();
