<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TransformsRequest;

/**
 * Removes the null byte from every string of the request (query string, form and JSON body, however deep).
 *
 * PostgreSQL cannot store a NUL in text or JSON, so a name or description that carries one is a 500 wherever it is
 * written, and no text a person means to send has one. It is removed rather than refused, so a client that adds one by
 * accident still gets its entry. It runs before `TrimStrings`, so what that sees is already clean. As a global middleware
 * it covers the web pages, the API, the MCP route and the API request each MCP tool call makes.
 */
final class StripNullBytes extends TransformsRequest
{
    /**
     * @param  string  $key
     */
    protected function transform($key, mixed $value): mixed
    {
        return is_string($value) ? str_replace("\0", '', $value) : $value;
    }
}
