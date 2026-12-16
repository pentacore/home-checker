<?php

declare(strict_types=1);

namespace App\Mcp;

use Illuminate\Support\Facades\File;

/**
 * The committed MCP tool manifest (`app/Mcp/schema/tools.json`), which is all the server needs to list and answer its tools, and the full body schemas of the tools it lists trimmed (`app/Mcp/schema/tool-schemas.json`).
 *
 * Reading them depends on nothing that generates them, so a request to `/mcp` never loads the OpenAPI generator (Scramble); `ToolCatalog` builds and writes the files.
 *
 * @phpstan-type Tool array{name: string, title: string, description: string, route: string, method: string, uri: string, path: list<string>, query: list<string>, has_body: bool, inputSchema: array<string, mixed>, annotations: array<string, bool>}
 */
final readonly class ToolManifest
{
    /**
     * The committed manifest file.
     */
    public function path(): string
    {
        return app_path('Mcp/schema/tools.json');
    }

    /**
     * The committed manifest.
     *
     * @return list<Tool>
     */
    public function load(): array
    {
        /** @var list<Tool> */
        return json_decode(File::get($this->path()), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * The committed file of full body schemas.
     */
    public function schemasPath(): string
    {
        return app_path('Mcp/schema/tool-schemas.json');
    }

    /**
     * The full body schema of each tool whose `body` the manifest lists trimmed, by tool name.
     *
     * @return array<string, array<string, mixed>>
     */
    public function bodySchemas(): array
    {
        /** @var array<string, array<string, mixed>> */
        return json_decode(File::get($this->schemasPath()), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * One manifest entry by tool name, or null when no tool has that name.
     *
     * @return Tool|null
     */
    public function tool(string $name): ?array
    {
        return array_find($this->load(), static fn (array $tool): bool => $tool['name'] === $name);
    }

    /**
     * The full JSON Schema of a tool's `body`: the kept one when the manifest lists it trimmed, else the one the manifest lists; null when no tool has that name or it takes no body.
     *
     * @return array<string, mixed>|null
     */
    public function bodySchema(string $name): ?array
    {
        $tool = $this->tool($name);

        if ($tool === null) {
            return null;
        }

        $body = $this->bodySchemas()[$name] ?? $tool['inputSchema']['properties']['body'] ?? null;

        return is_array($body) ? $body : null;
    }
}
