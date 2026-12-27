<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Api\TokenAbility;
use App\Invoices\InvoiceImport;
use App\Mcp\ToolManifest;
use App\Models\User;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\View\View;
use Inertia\Support\Header;
use InvalidArgumentException;
use stdClass;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * Asks for everything the application can answer someone with, and gives the whole answers back, to be searched.
 *
 * It goes by the router's own list, so a route that is added is asked for too. A route with a parameter that has no value
 * here is an error: give it one.
 *
 * - A page is asked for as HTML and as the JSON Inertia asks for, with the props that are loaded later.
 * - An API route is asked for with a token that has every ability, unless told otherwise. The pages call the same routes with the session.
 * - A tool of the MCP server is called when it reads.
 * - What changes something is sent without a body, and undone. That gives the refusals: 403, 404, 409 and 422.
 *
 * @phpstan-type Answer array{route: string, by: string, label: string, status: int, text: string, body: string}
 */
final class AnswerWalk
{
    /** A page as HTML, a page as Inertia's JSON, the API, and the MCP server. */
    public const array CHANNELS = ['html', 'json', 'api', 'mcp'];

    /**
     * Routes that are not asked for, by name or by address, and why. Downloads and signing out are asked for like the rest.
     */
    private const array LEFT_OUT = [
        'boost.*' => 'a development package, which is not in the image',
        'scramble.*' => 'the API reference: generated from the code, and only served in development',
        '_inertia/*' => 'the development tools of Inertia',
        'up' => 'the health check, which knows of no user',
        'mcp' => 'asked for through each of its tools',
    ];

    /** @var array<string, string> The token of each person, by id. */
    private array $tokens = [];

    /**
     * @param  array<string, list<int|string>>  $parameters  The values of each parameter, or of `route name:parameter`. A `route name?parameter` is one of the query, which the route is asked with too.
     * @param  array<string, list<array<string, mixed>>>  $queries  The queries a route is asked with, by its name, when one without a query does not show everything or is refused.
     * @param  list<string>|null  $abilities  Those of the tokens it asks the API and the MCP server with; null for every one there is.
     */
    public function __construct(private readonly TestCase $test, private readonly array $parameters, private readonly array $queries, private readonly ?array $abilities = null) {}

    /**
     * The same walk with other values of these parameters.
     *
     * @param  array<string, list<int|string>>  $parameters
     */
    public function with(array $parameters): self
    {
        $walk = new self($this->test, [...$this->parameters, ...$parameters], $this->queries, $this->abilities);
        $walk->tokens = $this->tokens;

        return $walk;
    }

    /**
     * Makes the tokens of these people now, so that two walks that are compared are made with the same ones.
     */
    public function withTokensOf(User ...$viewers): self
    {
        $walk = $this->with([]);

        foreach ($viewers as $viewer) {
            $walk->tokens[$viewer->id] ??= $viewer->createToken('t', $this->abilities ?? array_column(TokenAbility::cases(), 'value'))->plainTextToken;
        }

        return $walk;
    }

    /**
     * The same walk with tokens that have these abilities and no others.
     *
     * @param  list<string>  $abilities
     */
    public function withAbilities(array $abilities): self
    {
        return new self($this->test, $this->parameters, $this->queries, $abilities);
    }

    /**
     * @return list<RoutingRoute>
     */
    public static function routes(): array
    {
        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn (RoutingRoute $route): bool => ! Str::is(array_keys(self::LEFT_OUT), (string) $route->getName())
                && ! Str::is(array_keys(self::LEFT_OUT), $route->uri()),
        ));
    }

    /**
     * Every page, API route and tool that reads.
     *
     * @return list<Answer>
     */
    public function reads(User $viewer): array
    {
        $answers = [];

        foreach (self::routes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            foreach ($this->paths($route) as $path) {
                foreach ($this->queriesOf((string) $route->getName()) as $query) {
                    $address = $path.($query === [] ? '' : '?'.http_build_query($query));
                    $answers = [...$answers, ...($this->isApi($route)
                        ? [$this->answer($route, 'api', 'GET '.$address, $this->call($viewer, 'GET', $address))]
                        : $this->page($viewer, $route, $address))];
                }
            }
        }

        return [...$answers, ...$this->tools($viewer)];
    }

    /**
     * Every route that changes something, without a body. Nothing of it is kept.
     *
     * @return list<Answer>
     */
    public function writes(User $viewer): array
    {
        $answers = [];
        $disk = Storage::disk(InvoiceImport::DISK);
        $files = array_combine($disk->allFiles(), array_map($disk->get(...), $disk->allFiles()));

        foreach (self::routes() as $route) {
            foreach (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) as $method) {
                foreach ($this->paths($route) as $path) {
                    DB::beginTransaction();
                    $response = $this->isApi($route) ? $this->call($viewer, $method, $path) : $this->visit($viewer, $method, $path);
                    DB::rollBack();

                    $answers[] = $this->answer($route, $this->isApi($route) ? 'api' : 'html', $method.' '.$path, $response);
                }
            }
        }

        foreach ($files as $path => $contents) {
            $disk->put($path, (string) $contents);
        }

        return $answers;
    }

    /**
     * @return list<Answer>
     */
    private function page(User $viewer, RoutingRoute $route, string $address): array
    {
        $response = $this->visit($viewer, 'GET', $address);
        $answers = [$this->answer($route, 'html', 'GET '.$address, $response)];
        $page = $response->baseResponse->original ?? null;
        $page = $page instanceof View ? ($page->getData()['page'] ?? null) : null;

        if (! is_array($page)) {
            return $answers;
        }

        $headers = [Header::INERTIA => 'true', Header::VERSION => (string) $page['version']];
        $answers[] = $this->answer($route, 'json', 'GET '.$address.' as JSON', $this->visit($viewer, 'GET', $address, $headers));

        foreach ($page['deferredProps'] ?? [] as $props) {
            $answers[] = $this->answer($route, 'json', 'GET '.$address.' for '.implode(', ', $props), $this->visit($viewer, 'GET', $address, [
                ...$headers,
                Header::PARTIAL_COMPONENT => $page['component'],
                Header::PARTIAL_ONLY => implode(',', $props),
            ]));
        }

        return $answers;
    }

    /**
     * @return list<Answer>
     */
    private function tools(User $viewer): array
    {
        $answers = [];

        foreach (new ToolManifest()->load() as $tool) {
            if ($tool['method'] !== 'GET') {
                continue;
            }

            $route = Route::getRoutes()->getByName($tool['route']) ?? throw new InvalidArgumentException('No route for '.$tool['name']);

            foreach ($this->values($route) as $values) {
                foreach ($this->queriesOf($tool['route']) as $query) {
                    $arguments = [...array_map(strval(...), $values), ...$query];
                    $response = $this->call($viewer, 'POST', '/mcp', [
                        'jsonrpc' => '2.0',
                        'id' => 1,
                        'method' => 'tools/call',
                        'params' => ['name' => $tool['name'], 'arguments' => $arguments === [] ? new stdClass : $arguments],
                    ]);
                    $answers[] = $this->answer($route, 'mcp', trim($tool['name'].' '.implode(' ', $values).' '.http_build_query($query)), $response);
                }
            }
        }

        return $answers;
    }

    /**
     * A request with the session of someone who has just confirmed their password. It is the session that says who they are,
     * as in a browser, so that someone who may not sign in does not get in here either.
     *
     * @param  array<string, string>  $headers
     */
    private function visit(User $viewer, string $method, string $address, array $headers = []): TestResponse
    {
        $this->startOver();

        return $this->test->withSession([
            Auth::guard('web')->getName() => $viewer->id,
            'auth.password_confirmed_at' => now()->getTimestamp(),
        ])->call($method, $address, server: $this->serverHeaders($headers));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function call(User $viewer, string $method, string $address, array $body = []): TestResponse
    {
        $this->startOver();
        $this->tokens[$viewer->id] ??= $viewer->createToken('t', $this->abilities ?? array_column(TokenAbility::cases(), 'value'))->plainTextToken;

        return $this->test->json($method, $address, $body, ['Authorization' => 'Bearer '.$this->tokens[$viewer->id]]);
    }

    /**
     * The test app is reused between requests: forget who asked last, their session and how many requests they made.
     */
    private function startOver(): void
    {
        resolve('auth')->forgetGuards();
        $this->test->flushSession();
        Cache::flush();
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function serverHeaders(array $headers): array
    {
        return array_combine(array_map(fn (string $name): string => 'HTTP_'.strtoupper(strtr($name, '-', '_')), array_keys($headers)), $headers);
    }

    /**
     * The whole answer: the status, the headers, the body, and what the session keeps for the next page.
     *
     * @return Answer
     */
    private function answer(RoutingRoute $route, string $by, string $label, TestResponse $response): array
    {
        $body = match (true) {
            $response->baseResponse instanceof StreamedResponse => $response->streamedContent(),
            $response->baseResponse instanceof BinaryFileResponse => (string) file_get_contents($response->baseResponse->getFile()->getPathname()),
            default => (string) $response->getContent(),
        };

        return [
            'route' => (string) $route->getName(),
            'by' => $by,
            'label' => $label,
            'status' => $response->getStatusCode(),
            'text' => implode("\n", [$response->getStatusCode(), $response->headers, $body, serialize(session()->all())]),
            'body' => $body,
        ];
    }

    private function isApi(RoutingRoute $route): bool
    {
        return str_starts_with($route->uri(), 'api/');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queriesOf(string $name): array
    {
        $queries = $this->queries[$name] ?? [[]];

        foreach ($this->parameters as $parameter => $values) {
            if (str_starts_with($parameter, $name.'?')) {
                $queries = [...$queries, ...array_map(fn (int|string $value): array => [Str::after($parameter, '?') => $value], $values)];
            }
        }

        return $queries;
    }

    /**
     * The addresses of a route: one for each value of each of its parameters, and one without those that may be left out.
     *
     * @return list<string>
     */
    private function paths(RoutingRoute $route): array
    {
        $paths = array_map(fn (array $values): string => '/'.ltrim((string) preg_replace_callback(
            '/\{(\w+)\??}/',
            fn (array $match): string => (string) $values[$match[1]],
            $route->uri(),
        ), '/'), $this->values($route));

        if (str_contains($route->uri(), '?}')) {
            $paths[] = Str::before($paths[0], '/'.array_last($this->values($route)[0]));
        }

        return $paths;
    }

    /**
     * @return list<array<string, int|string>>
     */
    private function values(RoutingRoute $route): array
    {
        $combinations = [[]];

        foreach ($route->parameterNames() as $name) {
            $values = $this->parameters[$route->getName().':'.$name] ?? $this->parameters[$name]
                ?? throw new InvalidArgumentException(sprintf('Give {%s} of %s a value in the walk.', $name, $route->getName()));
            $next = [];

            foreach ($combinations as $combination) {
                foreach ($values as $value) {
                    $next[] = [...$combination, $name => $value];
                }
            }

            $combinations = $next;
        }

        return $combinations;
    }
}
