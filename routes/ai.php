<?php

declare(strict_types=1);

use App\Http\Middleware\RejectCrossSiteRequests;
use App\Http\Middleware\RequireJsonContentType;
use App\Mcp\HomeCheckerServer;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Mcp\Server\Middleware\ValidateOrigin;

// The MCP server answers only to a personal access token (`auth:sanctum`). This route is in neither the web nor the
// api group, so there is no session: a session cookie authenticates nothing here, and the tools call the API with
// the caller's own token, so the API's `ability:` middleware decides what a tool may do.
//
// The two guards go in front of the package's own middleware, which already reads the body. RejectCrossSiteRequests
// is the one Origin check: the package's ValidateOrigin would also let in any loopback origin.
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
    ...$package,
]]);
