<?php

declare(strict_types=1);

namespace App\Mcp;

use RuntimeException;

/**
 * A tool call's arguments were refused before any API request was sent; the message is written for the MCP client and becomes the tool error.
 */
final class ToolArgumentException extends RuntimeException {}
