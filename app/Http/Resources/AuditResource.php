<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Audit\Audit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Audit $resource
 */
final class AuditResource extends JsonResource
{
    /**
     * @return array{id: int, event: string, channel: string, tool: string|null, call_id: string|null, user_id: int|null, token_id: int|null, auditable_type: string, auditable_id: int, old_values: array<string, mixed>, new_values: array<string, mixed>, created_at: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            /** What happened: `created`, `updated`, `deleted`, or a more specific event such as `restored`. */
            'event' => $this->resource->event,
            /** Where the change came from: `web` (a signed-in session), `api` (a personal access token), `mcp` (an MCP tool call) or `cli` (the console). */
            'channel' => $this->resource->channel,
            /** The MCP tool that made the change, when the channel is `mcp`. */
            'tool' => $this->resource->tool,
            /** Groups the changes of one MCP tool call, when the channel is `mcp`. */
            'call_id' => $this->resource->call_id,
            /** The member who made the change; null for the console. */
            'user_id' => $this->resource->user_id,
            /** The personal access token the change was made with, when there was one. */
            'token_id' => $this->resource->token_id,
            /** The kind of record that changed, such as `household` or `member_income`. */
            'auditable_type' => $this->resource->auditable_type,
            /** The id of the record that changed. */
            'auditable_id' => $this->resource->auditable_id,
            /** The changed columns before the change, by column name; empty for a creation. */
            'old_values' => $this->resource->old_values,
            /** The changed columns after the change, by column name; empty for a deletion. */
            'new_values' => $this->resource->new_values,
            /** When the change was made, ISO 8601. */
            'created_at' => $this->resource->created_at->toIso8601String(),
        ];
    }
}
