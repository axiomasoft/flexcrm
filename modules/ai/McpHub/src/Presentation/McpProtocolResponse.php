<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Presentation;

use FlexCrm\Modules\McpHub\Contracts\McpFailure;
use FlexCrm\Modules\McpHub\Contracts\ToolResult;
use Illuminate\Http\JsonResponse;

final class McpProtocolResponse
{
    /** @param array{status: int, headers: array<string, string>, body: array<string, mixed>} $upstream */
    public static function fromUpstream(McpProtocolRequest $request, array $upstream, array $definitions, int $ttlMs, string $sunset): JsonResponse
    {
        $body = $upstream['body'];
        $headers = ['MCP-Protocol-Version' => $request->revision, 'Cache-Control' => 'no-store'];
        if ($request->revision === McpProtocolRequest::LEGACY_PROTOCOL_VERSION) {
            $headers += self::legacyHeaders($sunset);
        }
        if (isset($body['error'])) {
            $code = $body['error']['code'];
            $message = $body['error']['message'];
            if ($request->method === 'tools/call' && ($message === 'unknown_tool' || $code === -32003)) {
                $body = ['jsonrpc' => '2.0', 'id' => $request->id, 'result' => self::toolResult(ToolResult::error('tool_unavailable'))];

                return new JsonResponse($body, 200, $headers);
            }
            return self::failure(new McpFailure($message, $upstream['status'], $code), $request->id, $headers);
        }
        $body['result'] = match ($request->method) {
            'server/discover' => self::discovery($ttlMs),
            'tools/list' => [
                'resultType' => 'complete', 'cacheScope' => 'principal', 'ttlMs' => $ttlMs,
                'tools' => $definitions,
            ],
            'tools/call' => self::unpackToolResult($body['result']),
            'resources/list' => ['resultType' => 'complete', 'cacheScope' => 'principal', 'ttlMs' => $ttlMs] + $body['result'],
            'initialize' => array_replace($body['result'], ['serverInfo' => self::serverInfo()]),
            default => $body['result'],
        };

        return new JsonResponse($body, $upstream['status'], $headers);
    }

    /** @return array<string, string> */
    public static function legacyHeaders(string $sunset): array
    {
        return ['Deprecation' => 'true', 'Sunset' => $sunset];
    }

    /** @param array<string, string> $headers */
    public static function failure(McpFailure $failure, int|string|null $id = null, array $headers = []): JsonResponse
    {
        return new JsonResponse([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $failure->getCode(), 'message' => $failure->getMessage()],
        ], $failure->status, $headers + ['Cache-Control' => 'no-store']);
    }

    public static function quota(int $retry): JsonResponse
    {
        return new JsonResponse([
            'type' => 'urn:flexcrm:problem:rate_limit_exceeded',
            'title' => 'MCP rate limit exceeded',
            'status' => 429,
            'code' => 'rate_limit_exceeded',
        ], 429, ['Content-Type' => 'application/problem+json', 'Retry-After' => (string) $retry, 'Cache-Control' => 'no-store']);
    }

    /** @return array<string, mixed> */
    private static function discovery(int $ttlMs): array
    {
        return [
            'resultType' => 'complete',
            'cacheScope' => 'global',
            'ttlMs' => $ttlMs,
            'supportedProtocolVersions' => McpProtocolRequest::SUPPORTED_PROTOCOL_VERSIONS,
            'deprecatedProtocolVersions' => [
                McpProtocolRequest::LEGACY_PROTOCOL_VERSION => [
                    'deprecationWindowMonths' => 12, 'replacement' => McpProtocolRequest::PRIMARY_PROTOCOL_VERSION,
                ],
            ],
            'serverInfo' => self::serverInfo(),
            'capabilities' => [
                'tools' => ['listChanged' => false],
                'resources' => ['subscribe' => false],
                'extensions' => [
                    'ru.axioma.flexcrm/hitl-two-phase' => ['version' => '1.0', 'ttlSeconds' => 300, 'mrtr' => true],
                    'ru.axioma.flexcrm/progressive-discovery' => ['version' => '1.0'],
                ],
            ],
        ];
    }

    /** @return array{name: string, version: string} */
    private static function serverInfo(): array
    {
        return ['name' => 'flexcrm-mcp-hub', 'version' => '1.0.0'];
    }

    /** @return array<string, mixed> */
    private static function unpackToolResult(array $result): array
    {
        $payload = json_decode($result['content'][0]['text'], flags: JSON_THROW_ON_ERROR);

        return self::toolResult(new ToolResult(
            $payload->toolContent, $payload->toolError, ($result['resultType'] ?? $payload->resultType ?? null) === 'input_required',
        ));
    }

    /** @return array<string, mixed> */
    private static function toolResult(ToolResult $result): array
    {
        return [
            'resultType' => $result->inputRequired ? 'input_required' : 'complete',
            'cacheScope' => 'none',
            'isError' => $result->isError,
            'content' => [['type' => 'text', 'text' => json_encode($result->content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]],
            'structuredContent' => $result->content,
        ];
    }
}
