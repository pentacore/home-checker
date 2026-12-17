<?php

declare(strict_types=1);

namespace App\Mcp;

use Dedoc\Scramble\Contracts\RouteProvider;
use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\OperationBuilder;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use LogicException;

/**
 * The MCP tool manifest: one entry per `/api/v1` route, built from the OpenAPI document and `ToolMap`.
 *
 * Each `body` schema is listed trimmed by `LeanSchema` (fields nested below a body field by name only), and the full body schema of every trimmed tool is kept beside the manifest. The committed copies (`app/Mcp/schema/tools.json` and `app/Mcp/schema/tool-schemas.json`) are what the server reads, through `ToolManifest`; `build()` rebuilds both from the application. Only the generating command and the tests use this class: it needs Scramble's generator, which a request to `/mcp` must not load.
 *
 * @phpstan-import-type Tool from ToolManifest
 */
final readonly class ToolCatalog
{
    private const string SCHEMA_REFERENCE = '#/components/schemas/';

    /**
     * Schema keywords whose value is one schema.
     */
    private const array SCHEMA_KEYWORDS = ['items', 'additionalProperties', 'unevaluatedProperties', 'propertyNames', 'contains', 'not', 'if', 'then', 'else'];

    /**
     * Schema keywords whose value is a list of schemas.
     */
    private const array SCHEMA_LIST_KEYWORDS = ['anyOf', 'oneOf', 'allOf', 'prefixItems'];

    public function __construct(private Router $router, private OperationBuilder $operations, private RouteProvider $routes, private ToolManifest $manifest, private LeanSchema $lean) {}

    /**
     * Regenerates the manifest and the full body schemas, into the committed files unless another `$path` is given (the schemas then go to `schemasPathBeside($path)`), and returns how many of each they hold.
     *
     * @return array{tools: int, schemas: int}
     */
    public function write(?string $path = null): array
    {
        $catalog = $this->build();

        File::put($path ?? $this->manifest->path(), $this->encode($catalog['tools']));
        File::put($path === null ? $this->manifest->schemasPath() : self::schemasPathBeside($path), $this->encode($catalog['schemas']));

        return ['tools' => count($catalog['tools']), 'schemas' => count($catalog['schemas'])];
    }

    /**
     * Where `write($path)` puts the full body schemas: `$path` with its `.json` ending replaced by `.schemas.json` (appended when it has none).
     */
    public static function schemasPathBeside(string $path): string
    {
        return Str::replaceEnd('.json', '', $path).'.schemas.json';
    }

    /**
     * Either part of the catalog as the committed file holds it: pretty-printed, with a trailing newline.
     *
     * @param  list<Tool>|array<string, array<string, mixed>>  $value
     */
    public function encode(array $value): string
    {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * The manifest as `build()` lists it, with trimmed bodies.
     *
     * @return list<Tool>
     */
    public function generate(): array
    {
        return $this->build()['tools'];
    }

    /**
     * Builds the manifest from the application's routes and their OpenAPI operations, sorted by tool name, with each `body` trimmed by `LeanSchema`, and the full body schema of each tool it trimmed, sorted by tool name.
     *
     * The OpenAPI document is generated here, never read from Scramble's cache, and both parts have passed through JSON, so they compare equal to `ToolManifest::load()` and `ToolManifest::bodySchemas()` when the committed files are up to date.
     *
     * @return array{tools: list<Tool>, schemas: array<string, array<string, mixed>>}
     */
    public function build(): array
    {
        $document = $this->document();
        $schemas = $document['components']['schemas'] ?? [];
        $tools = [];
        $fullBodies = [];

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/v1/')) {
                [$tool, $fullBody] = $this->tool($route, $document['paths'] ?? [], $schemas);
                $tools[] = $tool;

                if ($fullBody !== null) {
                    $fullBodies[$tool['name']] = $fullBody;
                }
            }
        }

        usort($tools, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        ksort($fullBodies, SORT_STRING);

        return [
            'tools' => json_decode($this->encode($tools), true, flags: JSON_THROW_ON_ERROR),
            'schemas' => json_decode($this->encode($fullBodies), true, flags: JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * The OpenAPI document of the API, generated the way `scramble:export` does and passed through JSON so that it holds arrays only.
     *
     * @return array<string, mixed>
     */
    private function document(): array
    {
        $config = Scramble::getGeneratorConfig(Scramble::DEFAULT_API);

        $document = new Generator($this->operations, $this->routes)->generate($config)->spec($config->openApiVersion());

        /** @var array<string, mixed> */
        return json_decode(json_encode($document, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * The route's manifest entry, and the full schema of its body when the entry lists it trimmed.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $paths
     * @param  array<string, array<string, mixed>>  $schemas
     * @return array{Tool, array<string, mixed>|null}
     */
    private function tool(Route $route, array $paths, array $schemas): array
    {
        $routeName = (string) $route->getName();
        $name = ToolMap::NAMES[$routeName] ?? throw new LogicException(sprintf('Route %s (%s) has no tool: add it to ToolMap::NAMES.', $routeName, $route->uri()));
        [$method, $operation] = $this->operation($route, $paths);

        $path = array_values($route->parameterNames());
        $query = [];
        $properties = [];
        $required = [];

        foreach ($operation['parameters'] ?? [] as $parameter) {
            if (! in_array($parameter['in'], ['path', 'query'], true)) {
                continue;
            }

            // A list in the query string is documented as `scenarios[]`; the tool's argument is the list, named `scenarios`, which
            // the dispatcher sends as `scenarios[0]=..&scenarios[1]=..`.
            $argument = $parameter['in'] === 'query' && str_ends_with((string) $parameter['name'], '[]') ? mb_substr((string) $parameter['name'], 0, -2) : (string) $parameter['name'];

            if ($argument === 'body' || array_key_exists($argument, $properties)) {
                throw new LogicException(sprintf('Route %s has two arguments named %s.', $routeName, $argument));
            }

            if ($parameter['in'] === 'query') {
                $query[] = $argument;
            }

            if ($parameter['in'] === 'path' || ($parameter['required'] ?? false) === true) {
                $required[] = $argument;
            }

            $properties[$argument] = $this->parameterSchema($parameter, $schemas);
        }

        $documentedPath = array_values(array_diff(array_keys($properties), $query));

        if (array_diff($path, $documentedPath) !== [] || array_diff($documentedPath, $path) !== []) {
            throw new LogicException(sprintf('Route %s documents the path parameters [%s] but has [%s].', $routeName, implode(', ', $documentedPath), implode(', ', $path)));
        }

        $properties = [...array_intersect_key(array_flip($path), $properties), ...$properties];
        $body = $operation['requestBody']['content']['application/json']['schema'] ?? null;
        $fullBody = null;

        if ($body !== null) {
            $bodySchema = $this->schema($body, $schemas);
            $fullBody = is_array($bodySchema) ? [...$bodySchema, 'description' => $bodySchema['description'] ?? LeanSchema::PLACEHOLDER] : ['description' => LeanSchema::PLACEHOLDER];
            $properties['body'] = $this->lean->lean($name, $fullBody);

            if ($properties['body'] === $fullBody) {
                $fullBody = null;
            }

            if (($operation['requestBody']['required'] ?? false) === true || (is_array($bodySchema) && ($bodySchema['required'] ?? []) !== [])) {
                $required[] = 'body';
            }
        }

        $summary = mb_trim((string) ($operation['summary'] ?? ''));
        $description = mb_trim(Str::before(str_replace("\r\n", "\n", mb_trim((string) ($operation['description'] ?? ''))), "\n\n"));

        return [[
            'name' => $name,
            'title' => $summary,
            'description' => mb_trim((preg_match('/[.!?]$/', $summary) === 1 ? $summary : $summary.'.').' '.$description),
            'route' => $routeName,
            'method' => $method,
            'uri' => $route->uri(),
            'path' => $path,
            'query' => $query,
            'has_body' => $body !== null,
            'inputSchema' => array_filter([
                'type' => 'object',
                'properties' => $properties,
                'required' => [...$path, ...array_values(array_diff($required, $path))],
                'additionalProperties' => false,
            ], static fn (array|bool|string $value): bool => $value !== []),
            'annotations' => [
                'readOnlyHint' => $method === 'GET' || in_array($routeName, ToolMap::readOnly(), true),
                'destructiveHint' => $method === 'DELETE' || in_array($routeName, ToolMap::destructive(), true),
                'idempotentHint' => in_array($method, ['PUT', 'PATCH', 'DELETE'], true),
                'openWorldHint' => in_array($routeName, ToolMap::openWorld(), true),
            ],
        ], $fullBody];
    }

    /**
     * The route's documented operation and its HTTP method.
     *
     * Scramble documents a path relative to its `api_path` (`/me` for `api/v1/me` when that is `api/v1`) and in full when `api_path` is a pattern, so both keys are tried.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $paths
     * @return array{string, array<string, mixed>}
     */
    private function operation(Route $route, array $paths): array
    {
        $documented = ['/'.$route->uri(), '/'.mb_ltrim(Str::after($route->uri(), mb_trim((string) config('scramble.api_path'), '/')), '/')];

        foreach ($route->methods() as $method) {
            foreach ($documented as $key) {
                $operation = $paths[$key][mb_strtolower($method)] ?? null;

                if ($operation !== null) {
                    return [$method, $operation];
                }
            }
        }

        throw new LogicException(sprintf('Route %s (%s) is not in the OpenAPI document.', (string) $route->getName(), $route->uri()));
    }

    /**
     * The JSON schema of a path or query parameter, carrying the parameter's description and example.
     *
     * @param  array<string, mixed>  $parameter
     * @param  array<string, array<string, mixed>>  $schemas
     * @return array<string, mixed>
     */
    private function parameterSchema(array $parameter, array $schemas): array
    {
        $schema = $this->schema($parameter['schema'] ?? [], $schemas);
        $schema = is_array($schema) ? $schema : [];

        if (isset($parameter['description'])) {
            $schema['description'] = $this->plainDescription((string) $parameter['description']);
        }

        if (array_key_exists('example', $parameter) && ! array_key_exists('examples', $schema)) {
            $schema['examples'] = [$parameter['example']];
        }

        return $schema;
    }

    /**
     * A schema of the OpenAPI document as plain JSON Schema: every `$ref` to a component is replaced by that component without its `title`, which is only the component's name (keywords next to the `$ref` win), an empty `properties` is left out, an `allOf` of objects becomes one object, and an empty schema becomes `true`, so nothing has to be encoded as an empty JSON object. An enum's Markdown table becomes plain lines, and `uniqueItems` is dropped from a list of objects (Scramble sets it for a `distinct` rule on one field of the items, which does not make the items unique).
     *
     * A component that refers to itself stops at `{"type": "object"}` where it repeats.
     *
     * @param  array<string, array<string, mixed>>  $schemas
     * @param  list<string>  $resolving  The components being inlined around this schema.
     * @return array<string, mixed>|bool
     */
    private function schema(mixed $schema, array $schemas, array $resolving = []): array|bool
    {
        if (! is_array($schema)) {
            return $schema !== false;
        }

        if (is_string($schema['$ref'] ?? null)) {
            $name = Str::after($schema['$ref'], self::SCHEMA_REFERENCE);
            unset($schema['$ref']);

            if (in_array($name, $resolving, true)) {
                return [...['type' => 'object'], ...$schema];
            }

            $component = $schemas[$name] ?? throw new LogicException(sprintf('The OpenAPI document refers to the unknown schema %s.', $name));

            unset($component['title']);

            return $this->schema([...$component, ...$schema], $schemas, [...$resolving, $name]);
        }

        if ($schema === []) {
            return true;
        }

        foreach ($schema as $keyword => $value) {
            if ($keyword === 'properties' && is_array($value)) {
                $schema[$keyword] = array_map(fn (mixed $property): array|bool => $this->schema($property, $schemas, $resolving), $value);
            } elseif (in_array($keyword, self::SCHEMA_KEYWORDS, true) && is_array($value)) {
                $schema[$keyword] = $this->schema($value, $schemas, $resolving);
            } elseif (in_array($keyword, self::SCHEMA_LIST_KEYWORDS, true) && is_array($value)) {
                $schema[$keyword] = array_map(fn (mixed $member): array|bool => $this->schema($member, $schemas, $resolving), $value);
            }
        }

        if (($schema['properties'] ?? null) === []) {
            unset($schema['properties']);
        }

        if (is_string($schema['description'] ?? null)) {
            $schema['description'] = $this->plainDescription($schema['description']);
        }

        if (is_array($schema['items'] ?? null) && ($schema['items']['type'] ?? null) === 'object') {
            unset($schema['uniqueItems']);
        }

        return $this->withObjectsMerged($schema);
    }

    /**
     * A description without the Markdown table Scramble appends to an enum's (`| |`, `|---|`, then one `` | `value` <br/> explanation | `` row per case): the rows become `` - `value`: explanation `` lines after a blank line, which a model reads without the table markup.
     *
     * The `<!-- more -->` marker a rule's PHPDoc ends its listed part with becomes a blank line too (Scramble joins a PHPDoc's paragraphs with a space, so the marker is how the paragraph break survives), and `LeanSchema` lists the text before the first blank line.
     */
    private function plainDescription(string $description): string
    {
        $description = (string) preg_replace('/\s*'.preg_quote(LeanSchema::MARKER, '/').'\s*/', "\n\n", $description);

        $plain = preg_replace_callback(
            '/\s*^\| \|\n\|---\|\n((?:\|.*\|(?:\n|$))+)/m',
            static fn (array $table): string => "\n\n".implode("\n", array_map(
                static fn (string $row): string => '- '.preg_replace('/\s*<br\s*\/?>\s*/', ': ', mb_trim($row, " |\t")),
                explode("\n", mb_trim($table[1])),
            )),
            $description,
        );

        return mb_trim((string) $plain);
    }

    /**
     * Folds an `allOf` of plain object schemas into one object (the union of their properties and required names; of any other keyword the first one wins), which is how Scramble documents a request class together with body parameters declared on the controller.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function withObjectsMerged(array $schema): array
    {
        $members = $schema['allOf'] ?? null;

        if (! is_array($members) || array_any($members, static fn (mixed $member): bool => ! is_array($member) || ($member['type'] ?? null) !== 'object' || isset($member['allOf']))) {
            return $schema;
        }

        unset($schema['allOf']);
        $properties = [];
        $required = [];

        foreach ($members as $member) {
            $properties = [...$properties, ...$member['properties'] ?? []];
            $required = [...$required, ...$member['required'] ?? []];
            unset($member['properties'], $member['required']);
            $schema = [...$member, ...$schema];
        }

        return [...$schema, ...array_filter(['properties' => $properties, 'required' => array_values(array_unique($required))])];
    }
}
