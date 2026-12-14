<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Presentation;

use Closure;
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
use KnowKit\Bridge\Mcp\Server\AuthenticatedMcpContext;
use KnowKit\Bridge\Mcp\Server\CanonicalToolRegistry as KnowKitCanonicalToolRegistry;
use KnowKit\Bridge\Mcp\Server\DirectivePromptHandler;
use KnowKit\Bridge\Mcp\Server\McpBackend;
use KnowKit\Bridge\Mcp\Server\McpScopeAuthenticator as KnowKitMcpScopeAuthenticator;
use KnowKit\Bridge\Mcp\Server\McpTool as KnowKitMcpTool;
use KnowKit\Bridge\Mcp\Server\ResourceTemplateHandler;
use KnowKit\Bridge\Mcp\Server\StatelessMcpServer;
use KnowKit\Domain\ActorId;
use KnowKit\Domain\Decimal;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\InstanceId;
use KnowKit\Domain\KbId;
use KnowKit\Domain\Layers\DisclosureMode;
use KnowKit\Domain\Layers\ResolutionTier;
use KnowKit\Domain\Outcome;
use KnowKit\Domain\Scope as KnowKitScope;
use KnowKit\Domain\Sha256;
use KnowKit\Domain\TenantId;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Stateless Streamable HTTP MCP endpoint (`POST /mcp`, `GET /mcp -> 405`):
 * - Zero SSE streams in PHP-FPM (`rejectGetWith405`).
 * - Zero server-side session state in PHP-FPM memory or Redis.
 * - Executes `FlexMcpScopeAuthenticator` in `Tx0` strictly before body decoding and before any DB TX.
 * - Executes `StrictJsonLexicalGuard` strictly before `json_decode()` (`400 mcp.duplicate_json_key`).
 * - Supports Dual-Handshake (`2025-11-25`, `2026-03-26`, `2026-07-28`).
 * - Composes `KnowKit\Bridge\Mcp\Server\StatelessMcpServer` via `McpEnvelopeContext::toUpstreamServerRequest()`.
 */
final readonly class McpStreamableHttpController
{
    public const int DISCOVER_CACHE_TTL_MS = 30_000;

    /**
     * @param ?Closure(): int $monotonicClockNs Optional monotonic nanosecond clock source for pre-dispatch deadline accounting (`S03`)
     */
    public function __construct(
        private FlexMcpScopeAuthenticator $authenticator,
        private DynamicToolsetCatalog $catalog,
        private WireOperationMcpExecutor $executor,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
        private ?Closure $monotonicClockNs = null,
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
        $startedNs = $this->readMonotonicNs();

        return $this->handleRawInternal(
            requestUri: $request->getRequestUri(),
            headers: $request->headers->all(),
            rawBody: (string) $request->getContent(),
            startedMonotonicNs: $startedNs,
            entryClockNs: $startedNs,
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
        $entryClockNs = $this->readMonotonicNs();

        return $this->handleRawInternal(
            requestUri: $requestUri,
            headers: $headers,
            rawBody: $rawBody,
            startedMonotonicNs: $startedMonotonicNs ?? $entryClockNs,
            entryClockNs: $entryClockNs,
        );
    }

    /**
     * @param array<string, string|list<string>|null> $headers
     */
    private function handleRawInternal(
        string $requestUri,
        array $headers,
        string $rawBody,
        int $startedMonotonicNs,
        int $entryClockNs,
    ): Response {
        $startedNs = $startedMonotonicNs;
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

            // 4. Enforce optional client _meta.hostScopeHash / FlexCrm-Host-Scope-Hash against live scope
            if ($envelope->clientHostScopeHash !== null
                && ! hash_equals($scope->hostScopeHash, $envelope->clientHostScopeHash)) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'mcp.scope_epoch_stale',
                    detail: 'Client hostScopeHash does not match live server host_scope_hash.',
                    context: [
                        'provided_host_scope_hash' => $envelope->clientHostScopeHash,
                        'live_host_scope_hash' => $scope->hostScopeHash,
                    ],
                    httpStatusOverride: 409,
                );
            }

            if ($envelope->method === 'notifications/initialized' && $envelope->id === null) {
                return new Response(
                    content: '',
                    status: 202,
                    headers: ['Cache-Control' => 'no-store'],
                );
            }

            $result = $this->dispatchViaStatelessMcpServer($scope, $envelope, $headers, $startedNs, $entryClockNs);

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
     * @param array<string, string|list<string>|null> $headers
     * @return array<string, mixed>
     */
    private function dispatchViaStatelessMcpServer(
        FlexMcpScopeContext $scope,
        McpEnvelopeContext $envelope,
        array $headers,
        int $startedNs,
        int $entryClockNs,
    ): array {
        $transportHeaders = self::flattenHeadersForUpstream($headers);

        return match ($envelope->method) {
            'initialize' => $this->handleInitialize($scope, $envelope, $transportHeaders),
            'server/discover' => $this->handleDiscover($scope, $envelope, $transportHeaders),
            'tools/list' => $this->handleToolsList($scope, $envelope, $transportHeaders),
            'tools/call' => $this->handleToolsCall($scope, $envelope, $transportHeaders, $startedNs, $entryClockNs),
            default => $this->dispatchUnsupportedViaUpstream($scope, $envelope, $transportHeaders),
        };
    }

    /**
     * @param array<string, string> $transportHeaders
     * @return array<string, mixed>
     */
    private function handleInitialize(
        FlexMcpScopeContext $scope,
        McpEnvelopeContext $envelope,
        array $transportHeaders,
    ): array {
        $server = $this->buildUpstreamServer($scope, []);
        $upstreamResponse = $server->handle($envelope->toUpstreamServerRequest(), $transportHeaders);
        $upstreamResult = $this->unwrapUpstreamResult($upstreamResponse);

        return [
            'protocolVersion' => $envelope->protocolVersion,
            'stateless' => (bool) ($upstreamResult['stateless'] ?? true),
            'capabilities' => [
                'tools' => [
                    'listChanged' => true,
                ],
            ],
            'serverInfo' => [
                'name' => 'flexcrm-mcp-hub',
                'version' => '2.0.0',
            ],
        ];
    }

    /**
     * @param array<string, string> $transportHeaders
     * @return array<string, mixed>
     */
    private function handleDiscover(
        FlexMcpScopeContext $scope,
        McpEnvelopeContext $envelope,
        array $transportHeaders,
    ): array {
        $this->catalog->assertLiveScopeFresh($scope);
        $listing = $this->catalog->listToolsForTransport($scope, $envelope->catalogMode);
        $adapters = $this->makeDiscoveryAdapters($listing['tools']);

        $server = $this->buildUpstreamServer($scope, $adapters);
        $upstreamResponse = $server->handle($envelope->toUpstreamServerRequest(), $transportHeaders);
        $upstreamResult = $this->unwrapUpstreamResult($upstreamResponse);

        return [
            'protocolVersion' => $envelope->protocolVersion,
            'stateless' => (bool) ($upstreamResult['stateless'] ?? true),
            'resultType' => 'complete',
            'ttlMs' => self::DISCOVER_CACHE_TTL_MS,
            'cacheScope' => 'principal',
            'cache' => [
                'cacheScope' => 'principal',
                'ttlMs' => self::DISCOVER_CACHE_TTL_MS,
            ],
            'tools' => $listing['tools'],
            'domainSummary' => $listing['domainSummary'],
            'resourceTemplates' => $upstreamResult['resourceTemplates'] ?? [],
            'prompts' => $upstreamResult['prompts'] ?? [],
        ];
    }

    /**
     * @param array<string, string> $transportHeaders
     * @return array<string, mixed>
     */
    private function handleToolsList(
        FlexMcpScopeContext $scope,
        McpEnvelopeContext $envelope,
        array $transportHeaders,
    ): array {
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
        $adapters = $this->makeDiscoveryAdapters($listing['tools']);

        $server = $this->buildUpstreamServer($scope, $adapters);
        $upstreamResponse = $server->handle($envelope->toUpstreamServerRequest(), $transportHeaders);
        $this->unwrapUpstreamResult($upstreamResponse);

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
     * @param array<string, string> $transportHeaders
     * @return array<string, mixed>
     */
    private function handleToolsCall(
        FlexMcpScopeContext $scope,
        McpEnvelopeContext $envelope,
        array $transportHeaders,
        int $startedNs,
        int $entryClockNs,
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

        // W9 / S11 recursive boundary & zero-float check prior to upstream KnowKit schema check
        DynamicToolsetCatalog::assertBoundaryFreeRecursive($arguments, '$');

        $this->catalog->assertLiveScopeFresh($scope);
        $descriptor = $this->catalog->authorizeToolCall($scope, $toolName);
        /** @var array<string, mixed> $inputSchema */
        $inputSchema = is_array($descriptor['input_schema'] ?? null)
            ? $descriptor['input_schema']
            : ['type' => 'object', 'additionalProperties' => false, 'properties' => []];

        $deadlineNs = $startedNs + ($envelope->deadlineRemainingMs * 1_000_000);
        $approvalTicket = isset($envelope->meta['approvalTicket']) && is_string($envelope->meta['approvalTicket'])
            ? $envelope->meta['approvalTicket']
            : null;
        $explicitTaintAck = (bool) ($envelope->meta['explicitTaintAck'] ?? false);

        /** @var array<string, mixed>|null $capturedOutcome */
        $capturedOutcome = null;
        $executor = $this->executor;
        $toolAdapter = new class(
            $toolName,
            (string) ($descriptor['description'] ?? ''),
            $inputSchema,
            function (array $validatedArgs) use (
                $executor,
                $scope,
                $toolName,
                $deadlineNs,
                $startedNs,
                $entryClockNs,
                $approvalTicket,
                $explicitTaintAck,
                &$capturedOutcome,
            ): array {
                $dispatchNowNs = $this->currentMonotonicNs($startedNs, $entryClockNs);
                $capturedOutcome = $executor->execute(
                    scope: $scope,
                    toolName: $toolName,
                    rawArguments: $validatedArgs,
                    deadlineMonotonicNs: $deadlineNs,
                    nowMonotonicNs: $dispatchNowNs,
                    approvalTicket: $approvalTicket,
                    explicitTaintAck: $explicitTaintAck,
                );

                return is_array($capturedOutcome['structuredContent'] ?? null)
                    ? $capturedOutcome['structuredContent']
                    : [];
            },
        ) implements KnowKitMcpTool {
            /**
             * @param array<string, mixed> $inputSchema
             * @param \Closure(array<string, mixed>): array<string, mixed> $invoker
             */
            public function __construct(
                private readonly string $name,
                private readonly string $description,
                private readonly array $inputSchema,
                private readonly \Closure $invoker,
            ) {}

            public function name(): string
            {
                return $this->name;
            }

            public function description(): string
            {
                return $this->description;
            }

            public function inputSchema(): array
            {
                return $this->inputSchema;
            }

            public function execute(AuthenticatedMcpContext $context, array $arguments): array
            {
                return ($this->invoker)($arguments);
            }
        };

        $server = $this->buildUpstreamServer($scope, [$toolAdapter]);
        $upstreamResponse = $server->handle($envelope->toUpstreamServerRequest(), $transportHeaders);
        $upstreamResult = $this->unwrapUpstreamResult($upstreamResponse);

        $outcome = $capturedOutcome ?? [];
        $canonicalSingleText = WireOperationMcpExecutor::extractSingleCanonicalText($outcome);
        if ($canonicalSingleText !== null) {
            $reply = [
                'content' => [
                    [
                        'type' => 'text',
                        'text' => $canonicalSingleText,
                    ],
                ],
                'resultType' => (string) ($outcome['resultType'] ?? 'complete'),
                'ttlMs' => isset($outcome['ttlMs']) ? (int) $outcome['ttlMs'] : 0,
                'cacheScope' => (string) ($outcome['cacheScope'] ?? 'principal'),
                'isError' => (bool) ($outcome['isError'] ?? $upstreamResult['isError'] ?? false),
            ];

            if (isset($outcome['inputRequired']) && is_array($outcome['inputRequired'])) {
                $reply['inputRequired'] = $outcome['inputRequired'];
            }

            return $reply;
        }

        $structured = is_array($upstreamResult['structuredContent'] ?? null)
            ? $upstreamResult['structuredContent']
            : (is_array($outcome['structuredContent'] ?? null) ? $outcome['structuredContent'] : []);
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
            'isError' => (bool) ($outcome['isError'] ?? $upstreamResult['isError'] ?? false),
        ];

        if (isset($outcome['inputRequired']) && is_array($outcome['inputRequired'])) {
            $reply['inputRequired'] = $outcome['inputRequired'];
        }

        return $reply;
    }

    /**
     * @param array<string, string> $transportHeaders
     * @return array<string, mixed>
     */
    private function dispatchUnsupportedViaUpstream(
        FlexMcpScopeContext $scope,
        McpEnvelopeContext $envelope,
        array $transportHeaders,
    ): array {
        $server = $this->buildUpstreamServer($scope, []);
        $upstreamResponse = $server->handle($envelope->toUpstreamServerRequest(), $transportHeaders);

        return $this->unwrapUpstreamResult($upstreamResponse);
    }

    /**
     * @param list<array<string, mixed>> $toolDefinitions
     * @return list<KnowKitMcpTool>
     */
    private function makeDiscoveryAdapters(array $toolDefinitions): array
    {
        $adapters = [];
        foreach ($toolDefinitions as $def) {
            $name = (string) ($def['name'] ?? '');
            $description = (string) ($def['description'] ?? '');
            /** @var array<string, mixed> $inputSchema */
            $inputSchema = is_array($def['inputSchema'] ?? null)
                ? $def['inputSchema']
                : ['type' => 'object', 'additionalProperties' => false, 'properties' => []];

            $adapters[] = new class($name, $description, $inputSchema) implements KnowKitMcpTool {
                /**
                 * @param array<string, mixed> $inputSchema
                 */
                public function __construct(
                    private readonly string $name,
                    private readonly string $description,
                    private readonly array $inputSchema,
                ) {}

                public function name(): string
                {
                    return $this->name;
                }

                public function description(): string
                {
                    return $this->description;
                }

                public function inputSchema(): array
                {
                    return $this->inputSchema;
                }

                public function execute(AuthenticatedMcpContext $context, array $arguments): array
                {
                    throw new DomainProblem(
                        category: ProblemCategory::Internal,
                        errorCode: 'mcp.discovery_tool_not_executable',
                        detail: 'Discovery adapter cannot be executed directly.',
                        httpStatusOverride: 500,
                    );
                }
            };
        }

        return $adapters;
    }

    /**
     * @param list<KnowKitMcpTool> $tools
     */
    private function buildUpstreamServer(FlexMcpScopeContext $scope, array $tools): StatelessMcpServer
    {
        $knowKitScope = new KnowKitScope(
            tenantId: new TenantId(self::idToUlid($scope->accountId)),
            kbId: new KbId(self::idToUlid($scope->companyId)),
            actorId: new ActorId(self::idToUlid($scope->actorId)),
            purpose: 'flexcrm.mcp',
            policyEpoch: new Decimal((string) max(0, $scope->policyEpoch)),
            hostScopeHash: new Sha256($scope->hostScopeHash),
        );
        $authenticatedContext = new AuthenticatedMcpContext(
            instanceId: InstanceId::fromString('flexcrm-ai'),
            scope: $knowKitScope,
            audience: ['mcp:tools'],
            disclosureMode: DisclosureMode::IndexOnly,
        );

        $upstreamAuthenticator = new class($authenticatedContext) implements KnowKitMcpScopeAuthenticator {
            public function __construct(private readonly AuthenticatedMcpContext $ctx) {}

            public function authenticate(array $transportHeaders): AuthenticatedMcpContext
            {
                return $this->ctx;
            }
        };

        $backend = new class implements McpBackend {
            public function navigateOutline(AuthenticatedMcpContext $context, string $revisionId, int $maxDepth, int $limit): array
            {
                throw new DomainFailure(Outcome::Denied, 'knowledge_backend_unconfigured');
            }

            public function searchLayered(AuthenticatedMcpContext $context, string $query, ?string $stackId, int $topK): array
            {
                throw new DomainFailure(Outcome::Denied, 'knowledge_backend_unconfigured');
            }

            public function discloseEvidence(AuthenticatedMcpContext $context, string $selectionToken, ResolutionTier $tier, int $maxFragments): array
            {
                throw new DomainFailure(Outcome::Denied, 'knowledge_backend_unconfigured');
            }

            public function readUnits(AuthenticatedMcpContext $context, string $revisionId, array $unitIds): array
            {
                throw new DomainFailure(Outcome::Denied, 'knowledge_backend_unconfigured');
            }

            public function verifyGrounding(AuthenticatedMcpContext $context, string $selectionToken, string $responseText, array $citations): array
            {
                throw new DomainFailure(Outcome::Denied, 'knowledge_backend_unconfigured');
            }

            public function listResources(AuthenticatedMcpContext $context): array
            {
                return [];
            }

            public function readOutlineResource(AuthenticatedMcpContext $context, string $kb, string $revision): array
            {
                throw new DomainFailure(Outcome::Denied, 'resource_not_found');
            }

            public function readDigestResource(AuthenticatedMcpContext $context, string $kb, string $artifactId): array
            {
                throw new DomainFailure(Outcome::Denied, 'resource_not_found');
            }

            public function readCitationResource(AuthenticatedMcpContext $context, string $kb, string $citationId): array
            {
                throw new DomainFailure(Outcome::Denied, 'resource_not_found');
            }
        };

        return new StatelessMcpServer(
            authenticator: $upstreamAuthenticator,
            tools: new KnowKitCanonicalToolRegistry($tools),
            resources: new ResourceTemplateHandler($backend),
            prompts: new DirectivePromptHandler([]),
            cacheTtlMs: self::DISCOVER_CACHE_TTL_MS,
            cacheScope: 'tenant',
        );
    }

    /**
     * @param array<string, mixed> $upstreamResponse
     * @return array<string, mixed>
     */
    private function unwrapUpstreamResult(array $upstreamResponse): array
    {
        if (isset($upstreamResponse['error']) && is_array($upstreamResponse['error'])) {
            $err = $upstreamResponse['error'];
            $code = (int) ($err['code'] ?? -32603);
            $message = (string) ($err['message'] ?? 'mcp.invalid_request');
            $data = is_array($err['data'] ?? null) ? $err['data'] : [];

            if ($code === -32601 || $message === 'method_not_found') {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'mcp.method_not_found',
                    detail: sprintf('Unsupported JSON-RPC MCP method "%s".', (string) ($data['method'] ?? '')),
                    httpStatusOverride: 404,
                );
            }

            if ($code === -32003) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'mcp.forbidden',
                    detail: $message,
                    httpStatusOverride: 403,
                );
            }

            if ($code === -32600) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'mcp.invalid_request',
                    detail: $message,
                    httpStatusOverride: 400,
                );
            }

            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_tool_arguments',
                detail: sprintf('MCP parameter validation failed: %s.', $message),
                context: $data,
                httpStatusOverride: 422,
            );
        }

        /** @var array<string, mixed> $result */
        $result = is_array($upstreamResponse['result'] ?? null) ? $upstreamResponse['result'] : [];

        return $result;
    }

    /**
     * @param array<string, string|list<string>|null> $headers
     * @return array<string, string>
     */
    private static function flattenHeadersForUpstream(array $headers): array
    {
        $flat = [];
        foreach ($headers as $name => $value) {
            if (is_array($value)) {
                $first = $value[0] ?? null;
                if (is_string($first)) {
                    $flat[strtolower($name)] = $first;
                }
            } elseif (is_string($value)) {
                $flat[strtolower($name)] = $value;
            }
        }

        return $flat;
    }

    private static function idToUlid(string $rawId): string
    {
        if (preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $rawId) === 1) {
            return $rawId;
        }

        $hex = str_replace('-', '', $rawId);
        if (strlen($hex) !== 32 || ! ctype_xdigit($hex)) {
            $hex = substr(hash('sha256', $rawId), 0, 32);
        }

        $bits = '00';
        foreach (str_split($hex, 2) as $byte) {
            $bits .= str_pad(decbin((int) hexdec($byte)), 8, '0', STR_PAD_LEFT);
        }

        $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        $ulid = '';
        foreach (str_split($bits, 5) as $chunk) {
            $ulid .= $alphabet[(int) bindec($chunk)];
        }

        return $ulid;
    }

    private function readMonotonicNs(): int
    {
        return $this->monotonicClockNs !== null ? (int) ($this->monotonicClockNs)() : (int) hrtime(true);
    }

    private function currentMonotonicNs(int $startedNs, int $entryClockNs): int
    {
        $nowClockNs = $this->readMonotonicNs();
        $elapsedNs = max(0, $nowClockNs - $entryClockNs);
        if ($this->monotonicClockNs !== null) {
            return max($startedNs + $elapsedNs, $nowClockNs);
        }

        return $startedNs + $elapsedNs;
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
