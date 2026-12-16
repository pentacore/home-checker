<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Mcp\ToolManifest;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Support\UriTemplate;
use Override;

/**
 * The full JSON Schema of one tool's `body` argument, for the tools whose list entry shows the fields nested inside a body field by name only.
 */
final class ToolBodySchema extends Resource implements HasUriTemplate
{
    #[Override]
    protected string $mimeType = 'application/schema+json';

    #[Override]
    protected string $name = 'tool-body-schema';

    #[Override]
    protected string $title = 'Tool body schema';

    #[Override]
    protected string $description = "The full JSON Schema of the `body` argument of one tool, by the tool's name, for example `homechecker://schema/tools/homechecker_member_incomes_create`. The tool list shows the fields nested inside a body field by name only; read this before writing nested fields.";

    public function __construct(private readonly ToolManifest $manifest) {}

    #[Override]
    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('homechecker://schema/tools/{tool}');
    }

    public function handle(Request $request): Response
    {
        $name = (string) $request->get('tool');

        if ($this->manifest->tool($name) === null) {
            throw ValidationException::withMessages(['tool' => 'No tool has that name.']);
        }

        $schema = $this->manifest->bodySchema($name);

        if ($schema === null) {
            throw ValidationException::withMessages(['tool' => 'That tool takes no body.']);
        }

        return Response::text(json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
