<?php

declare(strict_types=1);

namespace App\Audit;

/**
 * Where a change came from.
 */
enum AuditChannel: string
{
    /** A signed-in browser session. */
    case Web = 'web';

    /** A direct API call with a personal access token. */
    case Api = 'api';

    /** An MCP tool call. */
    case Mcp = 'mcp';

    /** A console command or anything else without a request user. */
    case Cli = 'cli';
}
