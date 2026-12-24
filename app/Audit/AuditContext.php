<?php

declare(strict_types=1);

namespace App\Audit;

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Who and what is behind the change being written: the channel, the acting user and token, and for an MCP call the
 * tool and call id. A scoped binding, so one context serves one request or job; the MCP dispatcher sets the tool
 * around its in-process API call and clears it again.
 */
final class AuditContext
{
    private ?string $tool = null;

    private ?string $callId = null;

    /**
     * An explicit tool call is MCP; else a personal access token on the request user is API, any other request
     * user is a browser session, and so is a request that nobody is signed in for (a one-time link). The rest is the console.
     */
    public function channel(): AuditChannel
    {
        if ($this->tool !== null) {
            return AuditChannel::Mcp;
        }

        $user = $this->user();

        if (! $user instanceof User) {
            return request()->route() === null ? AuditChannel::Cli : AuditChannel::Web;
        }

        return $this->tokenId() === null ? AuditChannel::Web : AuditChannel::Api;
    }

    /**
     * The id of the request user, if any.
     */
    public function userId(): ?int
    {
        $user = $this->user();

        return $user instanceof User ? $user->id : null;
    }

    /**
     * The id of the personal access token the request user came in with, if any.
     */
    public function tokenId(): ?int
    {
        $user = $this->user();
        $token = $user instanceof User ? $user->currentAccessToken() : null;

        return $token instanceof PersonalAccessToken ? (int) $token->getKey() : null;
    }

    public function tool(): ?string
    {
        return $this->tool;
    }

    public function callId(): ?string
    {
        return $this->callId;
    }

    /**
     * Marks the changes that follow as made by one MCP tool call.
     */
    public function forTool(string $tool, string $callId): void
    {
        $this->tool = $tool;
        $this->callId = $callId;
    }

    public function clear(): void
    {
        $this->tool = null;
        $this->callId = null;
    }

    private function user(): mixed
    {
        return request()->user();
    }
}
