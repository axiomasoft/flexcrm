<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Presentation;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Modules\McpHub\Infrastructure\FlexMcpScopeAuthenticator;
use FlexCrm\Modules\McpHub\Infrastructure\McpEnvelopeContext;
use FlexCrm\Modules\McpHub\Infrastructure\StrictJsonLexicalGuard;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Stateless Streamable HTTP MCP endpoint (`POST /mcp`, `GET /mcp -> 405`):
 * - Zero SSE streams in PHP-FPM (`rejectGetWith405`).
 * - Zero server-side session state in PHP-FPM memory or Redis.
 * - Executes `FlexMcpScopeAuthenticator` in `Tx0` strictly before body decoding and before any DB TX.
 * - Executes `StrictJsonLexicalGuard` strictly before `json_decode()` (`400 mcp.duplicate_json_key`).
 * - Supports Dual-Handshake (`2025-11-25`, `2026-03-26`, `2026-07-28`).
 */
final readonly class McpStreamableHttpController
{
    public const int DISCOVER_CACHE_TTL_MS = 30_000;

    public function __construct(
        private FlexMcpScopeAuthenticator $authenticator,
        private DynamicToolsetCatalog $catalog,
        private WireOperationMcpExecutor $executor,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    public function rejectGetWith405(?Request $request = null): Response
    {
        $payload = [
            'type' => 'urn:flexcrm:error:mcp:method_not_allowed',
            'title' => 'Method Not Allowed',
            'status' => 405,
            'code' => 'mcp.method_not_allowed',
            'detail' => 'GET /mcp long-lived SSE streams are strictly forbidden in stateless PHP-FPM McpHub; use POST /mcp.',
        ];

        return new Response(
            content: json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            status: 405,
            headers: [
                'Allow' => 'POST',
                'Cache-Control' => 'no-store',
                'Content-Type' => 'application/problem+json',
            ],
        );
    }

    public function handlePost(Request $request): Response
    {
        return $this->handleRaw(
            requestUri: $request->getRequestUri(),
            headers: $request->headers->all(),
            rawBody: (string) $request->getContent(),
            startedMonotonicNs: (int) hrtime(true),
        );
    }

    /**
     * Pure HTTP-agnostic entrypoint used by both `handlePost(Request)` and deterministic tests.
     *
     * @param array<string, string|list<string>|null> $headers
     */
    #[\NoDiscard]
    public function handleRaw(
        string $requestUri,
        array $headers,
        string $rawBody,
        ?int $startedMonotonicNs = null,
    ): Response {
        $startedNs = $startedMonotonicNs ?? (int) hrtime(true);
        $envelopeId = null;

        try {
            // 1. Tx0 Authentication BEFORE reading/parsing JSON body and BEFORE any DB transaction (S04)
            $scope = $this->authenticator->authenticate($requestUri, $headers);

            // 2. S02 Strict lexical duplicate-key scan BEFORE json_decode()
            $decodedEnvelope = StrictJsonLexicalGuard::decodeStrictObject($rawBody);
            $rawId = $decodedEnvelope['id'] ?? null;
            if (is_int($rawId) || is_string($rawId)) {
                $envelopeId = $rawId;
            }

            // 3. Dual-Handshake normalization (2025-11-25 / 2026-03-26 / 2026-07-28; 0 server session state)
            $envelope = McpEnvelopeContext::fromEnvelopeAndHeaders($decodedEnvelope, $headers);
            $envelopeId = $envelope->id;

            if ($envelope->method === 'notifications/initialized' && $envelope->id === null) {
                return new Response(
                    content: '',
                    status: 202,
                    headers: ['Cache-Control' => 'no-store'],
                );
            }

            $result = $this->dispatchMethod($scope, $envelope, $startedNs);

            return $this->jsonRpcSuccessResponse($envelope->id, $envelope->protocolVersion, $result);
        } catch (DomainProblem $problem) {
            return $this->problemResponse($problem, $envelopeId);
        } catch (Throwable) {
            $internal = new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'mcp.service_unavailable',
                detail: 'Stateless MCP Hub encountered an unexpected internal error.',
                httpStatusOverride: 503,
            );

            return $this->problemResponse($internal, $envelopeId);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function dispatchMethod(
        FlexMcpScopeContext $scope,
        McpEnvelopeContext $envelope,
        int $startedNs,
    ): array {
        return match ($envelope->method) {
            'initialize' => [
                'protocolVersion' => $envelope->protocolVersion,
                'stateless' => true,
                'capabilities' => [
                    'tools' => [
                        'listChanged' => true,
                    ],
                ],
                'serverInfo' => [
                    'name' => 'flexcrm-mcp-hub',
                    'version' => '2.0.0',
                ],
            ],
            'server/discover' => $this->handleDiscover($scope, $envelope),
            'tools/list' => $this->handleToolsList($scope, $envelope),
            'tools/call' => $this->handleToolsCall($scope, $envelope, $startedNs),
            default => throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'mcp.method_not_found',
                detail: sprintf('Unsupported JSON-RPC MCP method "%s".', $envelope->method),
                httpStatusOverride: 404,
            ),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function handleDiscover(FlexMcpScopeContext $scope, McpEnvelopeContext $envelope): array
    {
        $this->catalog->assertLiveScopeFresh($scope);
        $listing = $this->catalog->listToolsForTransport($scope, $envelope->catalogMode);

        return [
            'protocolVersion' => $envelope->protocolVersion,
            'stateless' => true,
            'resultType' => 'complete',
            'ttlMs' => self::DISCOVER_CACHE_TTL_MS,
            'cacheScope' => 'principal',
            'cache' => [
                'cacheScope' => 'principal',
                'ttlMs' => self::DISCOVER_CACHE_TTL_MS,
            ],
            'tools' => $listing['tools'],
            'domainSummary' => $listing['domainSummary'],
            'resourceTemplates' => [],
            'prompts' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function handleToolsList(FlexMcpScopeContext $scope, McpEnvelopeContext $envelope): array
    {
        $this->catalog->assertLiveScopeFresh($scope);
        $cursor = isset($envelope->params['cursor']) && is_string($envelope->params['cursor'])
            ? $envelope->params['cursor']
            : null;
        $listing = $this->catalog->listToolsForTransport(
            $scope,
            $envelope->catalogMode,
            $cursor,
            DynamicToolsetCatalog::DEFAULT_FULL_PAGE_SIZE,
        );

        $response = [
            'tools' => $listing['tools'],
            'domainSummary' => $listing['domainSummary'],
            'resultType' => 'complete',
            'ttlMs' => self::DISCOVER_CACHE_TTL_MS,
            'cacheScope' => 'principal',
            'cache' => [
                'cacheScope' => 'principal',
                'ttlMs' => self::DISCOVER_CACHE_TTL_MS,
            ],
        ];

        if (array_key_exists('nextCursor', $listing)) {
            $response['nextCursor'] = $listing['nextCursor'];
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function handleToolsCall(
        FlexMcpScopeContext $scope,
        McpEnvelopeContext $envelope,
        int $startedNs,
    ): array {
        $toolName = $envelope->params['name'] ?? null;
        if (! is_string($toolName) || preg_match(CanonicalToolRegistry::TOOL_NAME_PATTERN, $toolName) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_tool_name',
                detail: 'tools/call params.name must match canonical dotless MCP tool pattern.',
                httpStatusOverride: 400,
            );
        }

        $rawArguments = $envelope->params['arguments'] ?? [];
        if (! is_array($rawArguments) || ($rawArguments !== [] && array_is_list($rawArguments))) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_tool_arguments',
                detail: 'tools/call params.arguments must be a JSON object.',
                httpStatusOverride: 400,
            );
        }
        /** @var array<string, mixed> $arguments */
        $arguments = $rawArguments;

        $deadlineNs = $startedNs + ($envelope->deadlineRemainingMs * 1_000_000);
        $approvalTicket = isset($envelope->meta['approvalTicket']) && is_string($envelope->meta['approvalTicket'])
            ? $envelope->meta['approvalTicket']
            : null;
        $explicitTaintAck = (bool) ($envelope->meta['explicitTaintAck'] ?? false);

        $outcome = $this->executor->execute(
            scope: $scope,
            toolName: $toolName,
            rawArguments: $arguments,
            deadlineMonotonicNs: $deadlineNs,
            nowMonotonicNs: $startedNs,
            approvalTicket: $approvalTicket,
            explicitTaintAck: $explicitTaintAck,
        );

        $structured = is_array($outcome['structuredContent'] ?? null) ? $outcome['structuredContent'] : [];
        $canonicalText = $this->jcs->canonicalizeValue($structured, true);

        $reply = [
            'content' => [
                [
                    'type' => 'text',
                    'text' => $canonicalText,
                ],
            ],
            'structuredContent' => $structured,
            'resultType' => (string) ($outcome['resultType'] ?? 'complete'),
            'ttlMs' => isset($outcome['ttlMs']) ? (int) $outcome['ttlMs'] : 0,
            'cacheScope' => (string) ($outcome['cacheScope'] ?? 'principal'),
            'isError' => (bool) ($outcome['isError'] ?? false),
        ];

        if (isset($outcome['inputRequired']) && is_array($outcome['inputRequired'])) {
            $reply['inputRequired'] = $outcome['inputRequired'];
        }

        return $reply;
    }

    /**
     * @param array<string, mixed> $result
     */
    private function jsonRpcSuccessResponse(
        int|string|null $id,
        string $protocolVersion,
        array $result,
    ): Response {
        $envelope = [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ];

        return new Response(
            content: $this->jcs->canonicalizeValue($envelope, true),
            status: 200,
            headers: [
                'Cache-Control' => 'no-store',
                'Content-Type' => 'application/json',
                'MCP-Protocol-Version' => $protocolVersion,
            ],
        );
    }

    private function problemResponse(DomainProblem $problem, int|string|null $id): Response
    {
        $status = $problem->httpStatus();
        $rpcCode = match ($status) {
            400 => -32600,
            401 => -32001,
            403 => -32003,
            404 => -32601,
            409 => -32009,
            422 => -32602,
            504 => -32004,
            default => -32603,
        };

        $publicCode = $problem->legacyV1Code() ?? $problem->errorCode;
        $headers = [
            'Cache-Control' => 'no-store',
            'Content-Type' => 'application/json',
        ];
        if (isset($problem->context['www_authenticate']) && is_string($problem->context['www_authenticate'])) {
            $headers['WWW-Authenticate'] = $problem->context['www_authenticate'];
        }

        $data = ['error_code' => $problem->errorCode];
        foreach ($problem->context as $k => $v) {
            if ($k !== 'www_authenticate') {
                $data[$k] = $v;
            }
        }

        $body = [
            'jsonrpc' => '2.0',
            'id' => $id,
            'code' => $publicCode,
            'error_code' => $problem->errorCode,
            'error' => [
                'code' => $rpcCode,
                'message' => $problem->errorCode,
                'detail' => $problem->getMessage(),
                'data' => $data,
            ],
        ];

        return new Response(
            content: json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            status: $status,
            headers: $headers,
        );
    }
}
