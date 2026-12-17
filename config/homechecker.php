<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| API and MCP limits
|--------------------------------------------------------------------------
|
| How many requests one client may send to `/api/v1` and `/mcp` together. A client is its personal access token, or
| the signed-in member for the first-party session, or the address when neither is known. An MCP tool call counts
| once: the `/mcp` request is counted and the API request it makes in process is not counted again. More is a 429
| with `Retry-After`. The login, two-factor and passkey throttles of Fortify are separate and unchanged.
|
*/

return [

    'api' => [
        'requests_per_minute' => (int) env('HOMECHECKER_API_REQUESTS_PER_MINUTE', 120),
    ],

];
