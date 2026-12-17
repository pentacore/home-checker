<?php

declare(strict_types=1);

namespace App\Mcp;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Override;
use stdClass;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The MCP tool of one API operation, built from its manifest entry: it lists the entry's name, texts, input schema and hints, and answers a call with the API's own response.
 *
 * @phpstan-import-type Tool from ToolManifest as ToolEntry
 */
final class ApiTool extends Tool
{
    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * @param  ToolEntry  $tool  One manifest entry.
     */
    public function __construct(private readonly array $tool) {}

    #[Override]
    public function name(): string
    {
        return $this->tool['name'];
    }

    #[Override]
    public function title(): string
    {
        return $this->tool['title'];
    }

    #[Override]
    public function description(): string
    {
        return $this->tool['description'];
    }

    /**
     * The tool as `tools/list` shows it. `properties` is always there and always a JSON object, also for a tool without arguments.
     *
     * @return array{name: string, title: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>}
     */
    #[Override]
    public function toArray(): array
    {
        return [
            'name' => $this->name(),
            'title' => $this->title(),
            'description' => $this->description(),
            'inputSchema' => [...$this->tool['inputSchema'], 'properties' => $this->tool['inputSchema']['properties'] ?? new stdClass],
            'annotations' => ['title' => $this->title(), ...$this->tool['annotations']],
        ];
    }

    /**
     * Sends the operation's API request, as the caller, and returns its answer: JSON as JSON, an empty answer as `Done.`, a 4xx as a tool error with `{status, message, errors?}` (`retry_after` in seconds as well for a 429; a token without the ability is the API's 403), a 5xx as a tool error with `{status, message}` where the message is only the status text, and a refused argument or an answer that cannot be returned (a redirect, a streamed or file response) as a tool error in plain words.
     */
    public function handle(Request $request, ApiDispatcher $dispatcher): Response
    {
        try {
            $response = $dispatcher->dispatch($this->tool, $request->all());
        } catch (ToolArgumentException $toolArgumentException) {
            return Response::error($toolArgumentException->getMessage());
        }

        $status = $response->getStatusCode();
        $content = $response instanceof StreamedResponse || $response instanceof BinaryFileResponse ? false : $response->getContent();

        if ($content === false || ($status >= 300 && $status < 400)) {
            return Response::error(sprintf('The operation answered with a response this tool cannot return (status %d).', $status));
        }

        $isJson = $content !== '' && json_validate($content);

        if ($status >= 500) {
            return Response::error(json_encode($this->error($status, null), self::JSON_FLAGS));
        }

        if ($status >= 400) {
            return Response::error(json_encode($this->error($status, $isJson ? json_decode($content, true, flags: JSON_THROW_ON_ERROR) : null, $response->headers->get('Retry-After')), self::JSON_FLAGS));
        }

        return match (true) {
            $content === '' => Response::text('Done.'),
            $isJson => Response::json(json_decode($content, false, flags: JSON_THROW_ON_ERROR)),
            default => Response::text($content),
        };
    }

    /**
     * The API's error answer for the agent: the status, the API's message (the status text when the answer has none, and always for a 5xx, whose body is passed as null), when the API sent them the field `errors`, and for a 429 `retry_after`, the seconds of its `Retry-After` header.
     *
     * @return array{status: int, message: string, errors?: mixed, retry_after?: int}
     */
    private function error(int $status, mixed $body, ?string $retryAfter = null): array
    {
        $body = is_array($body) ? $body : [];
        $error = [
            'status' => $status,
            'message' => is_string($body['message'] ?? null) && $body['message'] !== '' ? $body['message'] : HttpResponse::$statusTexts[$status] ?? 'The request failed.',
        ];

        if (array_key_exists('errors', $body)) {
            $error['errors'] = $body['errors'];
        }

        if ($status === 429 && $retryAfter !== null && ctype_digit($retryAfter)) {
            $error['retry_after'] = (int) $retryAfter;
        }

        return $error;
    }
}
