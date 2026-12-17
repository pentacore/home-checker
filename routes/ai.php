<?php

declare(strict_types=1);

use App\Http\Middleware\RejectCrossSiteRequests;
use App\Http\Middleware\RequireJsonContentType;
use App\Http\Middleware\RequirePersonalAccessToken;
use App\Mcp\HomeCheckerServer;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Mcp\Server\Middleware\ValidateOrigin;

// Only a Sanctum personal access token authenticates the MCP server; cookies of any kind are rejected. `auth:sanctum`
// alone would also accept the web guard's user (a "remember me" cookie can supply one without a session), so
// RequirePersonalAccessToken follows it. The route is in neither the web nor the api group, so there is no session
// either, and the tools call the API with the caller's own token, so the API's `ability:` middleware decides what a
// tool may do.
//
// The two guards go in front of the package's own middleware, which already reads the body. RejectCrossSiteRequests
// is the one Origin check: the package's ValidateOrigin would also let in any loopback origin.
// `throttle:api` counts the request against the token's one limit for the API and MCP together.
// AddWwwAuthenticateHeader sits outside `auth:sanctum` so that it sees the 401 and can add its header.
$route = Mcp::web('/mcp', HomeCheckerServer::class);
$package = array_values(array_filter(
    $route->middleware(),
    static fn (mixed $middleware): bool => ! in_array($middleware, [ValidateOrigin::class, AddWwwAuthenticateHeader::class], true),
));
$route->setAction([...$route->getAction(), 'middleware' => [
    RejectCrossSiteRequests::class,
    RequireJsonContentType::class,
    AddWwwAuthenticateHeader::class,
    'auth:sanctum',
    RequirePersonalAccessToken::class,
    // One count with the API (App\Api\RateLimits): the API request of a tool call is not counted again.
    'throttle:api',
    ...$package,
]]);
