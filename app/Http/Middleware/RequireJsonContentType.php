<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses, with a 415, a request whose Content-Type is not `application/json` (parameters such as `; charset=utf-8`
 * are allowed and the case does not matter), before anything reads its body.
 *
 * It guards the MCP server: a web page can make a browser send a `text/plain`, form or multipart POST to another
 * origin without asking (no CORS preflight), but never an `application/json` one. Without this check a JSON-RPC
 * message sent as `text/plain` would be read and run, were it ever to carry credentials the page does not control.
 */
final class RequireJsonContentType
{
    public function handle(Request $request, Closure $next): Response
    {
        $mediaType = mb_strtolower(mb_trim(explode(';', (string) $request->headers->get('Content-Type'), 2)[0]));

        if ($mediaType !== 'application/json') {
            return response()->json(['message' => 'The MCP server accepts only JSON: send Content-Type: application/json.'], 415);
        }

        return $next($request);
    }
}
