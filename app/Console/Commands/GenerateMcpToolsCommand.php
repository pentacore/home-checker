<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Mcp\ToolCatalog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('homechecker:generate-mcp-tools {--path= : Write the manifest to this file, and the full body schemas beside it (its .json ending replaced by .schemas.json), instead of the committed files}')]
#[Description('Regenerate the MCP tool manifest (app/Mcp/schema/tools.json) and the full body schemas of the tools it lists trimmed (app/Mcp/schema/tool-schemas.json) from the API document and the tool map')]
final class GenerateMcpToolsCommand extends Command
{
    public function handle(ToolCatalog $catalog): int
    {
        $path = $this->option('path');
        $path = is_string($path) && $path !== '' ? $path : null;

        $written = $catalog->write($path);

        $this->info(sprintf(
            'Wrote %d tools to %s and %d full body schemas to %s.',
            $written['tools'],
            $path ?? 'app/Mcp/schema/tools.json',
            $written['schemas'],
            $path === null ? 'app/Mcp/schema/tool-schemas.json' : ToolCatalog::schemasPathBeside($path),
        ));

        return self::SUCCESS;
    }
}
