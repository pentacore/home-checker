<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Audit\AuditContext;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Answers an MCP tool call by sending the tool's API request through the application, in process, as the caller:
 * the request carries the MCP request's `Authorization` header, so the API authenticates the very same token and its
 * own `ability:` middleware, scoping, validation and error shapes apply. Nothing about authorization is decided here.
 *
 * @phpstan-import-type Tool from ToolManifest
 */
final readonly class ApiDispatcher
{
    /**
     * The attribute that marks the API request of a tool call: the `/mcp` request that carries the call was already counted by the `api` rate limiter, so the API request is not counted again (`App\Api\RateLimits`). A request attribute is set only by the application, never by a client.
     */
    public const string COUNTED_BY_MCP = 'homechecker.counted_by_mcp';

    public function __construct(private Router $router, private Kernel $kernel, private AuthManager $auth, private AuditContext $audit) {}

    /**
     * Sends the API request of `$tool` and returns the API's response.
     *
     * The request runs through the HTTP kernel with the whole `api` middleware group. The authentication guards are forgotten before it, so the API resolves the caller from the request's own `Authorization` header and not from a user the guards remember from the MCP request or from an earlier call, and again after it, so no call leaves its user behind for the next one. Every change the call writes is audited as that tool's (`ToolMap::auditedAs()`), under one call id, and the audit context is cleared again; afterwards the MCP request is the container's request again. Nothing here limits how long the request may take.
     *
     * @param  Tool  $tool  One manifest entry.
     * @param  array<string, mixed>  $arguments  The tool call's arguments: path and query arguments by name, the JSON body as `body`.
     *
     * @throws ToolArgumentException when an argument is unknown, a path argument is missing or cannot be put in the URL, or the arguments address another operation; the message is written for the MCP client
     */
    public function dispatch(array $tool, array $arguments): JsonResponse|Response
    {
        $this->ensureArgumentsAreKnown($tool, $arguments);

        $path = [];

        foreach ($tool['path'] as $name) {
            $path[$name] = $this->pathValue($name, $arguments[$name] ?? null);
        }

        $outer = resolve('request');
        $request = $this->request($tool, $arguments, $path, $outer);

        $this->ensureRequestReachesTool($tool, $path, $request);

        $this->auth->forgetGuards();
        $this->audit->forTool(ToolMap::auditedAs($tool['name']), (string) Str::uuid());

        try {
            return $this->kernel->handle($request);
        } finally {
            $this->audit->clear();
            app()->instance('request', $outer);
            Facade::clearResolvedInstance('request');
            $this->auth->forgetGuards();
        }
    }

    /**
     * The API request of a tool call, addressed to the host the MCP request came in on and carrying its token, User-Agent and client address.
     *
     * It is the very request the kernel gets (`Request::createFromBase()` has already made the JSON body its input), so what the route guard sees is what the router will see.
     *
     * @param  Tool  $tool
     * @param  array<string, mixed>  $arguments
     * @param  array<string, string>  $path  The path arguments as text, by name.
     *
     * @throws ToolArgumentException when the body has a `_method` field, which would change the request's method
     */
    private function request(array $tool, array $arguments, array $path, Request $outer): Request
    {
        $placeholders = [];

        foreach ($path as $name => $value) {
            $placeholders['{'.$name.'}'] = rawurlencode($value);
        }

        $query = Arr::query(Arr::only($arguments, $tool['query']));
        $hasBody = $tool['has_body'] && array_key_exists('body', $arguments);

        throw_if($hasBody && is_array($arguments['body']) && array_key_exists('_method', $arguments['body']), ToolArgumentException::class, 'The body cannot have a field named "_method".');

        $server = [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_USER_AGENT' => (string) $outer->userAgent(),
            'REMOTE_ADDR' => (string) $outer->ip(),
        ];

        $authorization = $outer->headers->get('Authorization');

        if (is_string($authorization) && $authorization !== '') {
            $server['HTTP_AUTHORIZATION'] = $authorization;
        }

        if ($hasBody) {
            $server['CONTENT_TYPE'] = 'application/json';
        }

        $request = Request::createFromBase(Request::create(
            $outer->getSchemeAndHttpHost().'/'.strtr($tool['uri'], $placeholders).($query === '' ? '' : '?'.$query),
            $tool['method'],
            server: $server,
            content: $hasBody ? json_encode($arguments['body'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
        ));

        // One tool call per `/mcp` request (laravel/mcp takes no JSON-RPC batch), and that request was counted.
        $request->attributes->set(self::COUNTED_BY_MCP, true);

        return $request;
    }

    /**
     * Refuses an argument that is not one of the tool's path or query arguments or its `body`, so a misspelled name is never dropped silently.
     *
     * @param  Tool  $tool
     * @param  array<string, mixed>  $arguments
     *
     * @throws ToolArgumentException
     */
    private function ensureArgumentsAreKnown(array $tool, array $arguments): void
    {
        $accepted = [...$tool['path'], ...$tool['query'], ...($tool['has_body'] ? ['body'] : [])];

        foreach (array_keys($arguments) as $name) {
            throw_unless(in_array($name, $accepted, true), ToolArgumentException::class, sprintf(
                'Unknown argument "%s". This tool accepts %s.',
                $name,
                $accepted === [] ? 'no arguments' : implode(', ', $accepted),
            ));
        }
    }

    /**
     * A path argument as the text that goes in the URL.
     *
     * @throws ToolArgumentException when it is missing, not a string or a number, or a dot segment (`.`, `..`), which a URL resolves away
     */
    private function pathValue(string $name, mixed $value): string
    {
        if ($value === null || $value === '') {
            throw new ToolArgumentException(sprintf('The argument "%s" is required.', $name));
        }

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            throw new ToolArgumentException(sprintf('The argument "%s" must be a string or a number.', $name));
        }

        if (in_array($value, ['.', '..'], true)) {
            throw new ToolArgumentException(sprintf('The argument "%s" cannot be "." or "..".', $name));
        }

        return (string) $value;
    }

    /**
     * Refuses a request the router would hand to another operation than the tool's, or to the tool's own route with other parameter values than the path arguments: a `/` in an argument can do both, and so can an argument that is the literal segment of a sibling route. A request no route matches goes on to the kernel, which answers the API's 404 or 405.
     *
     * @param  Tool  $tool
     * @param  array<string, string>  $path  The path arguments as text, by name, in the route's order.
     *
     * @throws ToolArgumentException
     */
    private function ensureRequestReachesTool(array $tool, array $path, Request $request): void
    {
        try {
            $route = $this->router->getRoutes()->match($request);
        } catch (HttpExceptionInterface) {
            return;
        }

        throw_if($route->getName() !== $tool['route'], ToolArgumentException::class, sprintf('These path arguments address another operation (%s).', (string) $route->getName()));

        $received = array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $route->originalParameters());

        if ($received !== $path) {
            $moved = array_diff_assoc($received, $path);

            throw new ToolArgumentException(sprintf('These path arguments would reach the operation as other values (%s).', implode(', ', array_map(
                static fn (string $name, string $value): string => sprintf('"%s" as "%s"', $name, $value),
                array_keys($moved),
                $moved,
            ))));
        }
    }
}
