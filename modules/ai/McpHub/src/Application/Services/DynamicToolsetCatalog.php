<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Services;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use KnowKit\ContextCompilers\Codec\CompactMarkdownCodec;
use KnowKit\ContextCompilers\Compiler\PromptCacheCompiler;
use KnowKit\ContextCompilers\Contracts\PromptCacheCompilerInterface;
use KnowKit\ContextCompilers\Domain\CacheProfile;
use KnowKit\ContextCompilers\Domain\CacheSemantics;
use KnowKit\ContextCompilers\Domain\CompiledContextEnvelope;
use KnowKit\Domain\ActorId;
use KnowKit\Domain\Contract\ContractValidator;
use KnowKit\Domain\Contract\HashDomain;
use KnowKit\Domain\Contract\JsonObject;
use KnowKit\Domain\Contract\SchemaSet;
use KnowKit\Domain\Decimal;
use KnowKit\Domain\EvidenceSet;
use KnowKit\Domain\Fingerprint;
use KnowKit\Domain\KbId;
use KnowKit\Domain\Layers\DeliveryMode;
use KnowKit\Domain\Layers\DisclosureMode;
use KnowKit\Domain\Layers\LayerBacking;
use KnowKit\Domain\Layers\LayerBudgetPolicy;
use KnowKit\Domain\Layers\LayerId;
use KnowKit\Domain\Layers\LayerNode;
use KnowKit\Domain\Layers\MergeStrategy;
use KnowKit\Domain\Layers\ResolutionTier;
use KnowKit\Domain\Layers\ResolvedLayerStack;
use KnowKit\Domain\Layers\TrustTier;
use KnowKit\Domain\Scope;
use KnowKit\Domain\Sha256;
use KnowKit\Domain\TenantId;
use KnowKit\Domain\Ulid;
use stdClass;

/**
 * Provider-Adaptive Progressive Tool Discovery (`knowkit/context-compilers`, 8 Pinned Meta-Tools),
 * 5D access narrowing ($D_1 \cap D_2 \cap D_3 \cap D_4$), runtime W9/S11 recursive boundary/zero-float
 * validation, and live `{authz:<account_id>}` epoch revocation (`host_scope_hash`, `<scope_delta>`,
 * `notifications/tools/list_changed`).
 */
final readonly class DynamicToolsetCatalog
{
    public const int DEFAULT_FULL_PAGE_SIZE = 50;

    /** @var list<string> */
    public const array PINNED_META_TOOLS = [
        'knowledge_disclose_evidence',
        'knowledge_search',
        'mcp_confirmation_status',
        'mcp_describe_tool',
        'mcp_discover_tools',
        'mcp_invoke_tool',
        'mcp_list_domains',
        'office_protocol',
    ];

    /** @var list<string> */
    private const array NORMALIZED_BOUNDARY_KEYS = [
        'tenantid',
        'accountid',
        'companyid',
        'activecompanyid',
        'actorid',
        'actoruserid',
        'activeroleid',
        'scope',
        'grants',
        'hostscopehash',
        'policyepoch',
        'incarnation',
    ];

    /**
     * @param ?Closure(string, string): array{pol: int, rev: int, rol: int, seat: int} $liveAuthzEpochReader Reads `{authz:<account_id>}`. A bound reader must return all four integer epochs; a missing key fails closed.
     * @param ?Closure(string): ?array<string, mixed> $liveEntitlementReader Reads `{ent:<accountId>}` snapshot
     * @param ?Closure(array<string, mixed>): void $mcpNotificationSink Receives outbound JSON-RPC notifications (`notifications/tools/list_changed`)
     */
    public function __construct(
        private CanonicalToolRegistry $registry,
        private ?Closure $liveAuthzEpochReader = null,
        private ?Closure $liveEntitlementReader = null,
        private ?Closure $mcpNotificationSink = null,
        private PromptCacheCompilerInterface $promptCacheCompiler = new PromptCacheCompiler(),
    ) {}

    /**
     * Runtime W9 / S11 guard: recursively rejects forbidden boundary keys (at any nesting depth,
     * including camelCase/mixed-case) and any `float` values (`is_float($value)`).
     *
     * @param array<array-key, mixed> $rawArgs
     */
    public static function assertBoundaryFreeRecursive(array $rawArgs, string $path = '$', int $depth = 0): void
    {
        if ($depth > 48) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.arguments_depth_exceeded',
                detail: sprintf('MCP tool arguments nesting depth exceeded at "%s".', $path),
                context: ['path' => $path],
                httpStatusOverride: 422,
            );
        }

        $isList = array_is_list($rawArgs);

        foreach ($rawArgs as $key => $value) {
            if (! $isList || is_string($key)) {
                $fieldName = (string) $key;
                $childPath = $path.'.'.$fieldName;
                if (self::isForbiddenBoundaryKey($fieldName)) {
                    throw new DomainProblem(
                        category: ProblemCategory::Validation,
                        errorCode: 'mcp.boundary_argument_forbidden',
                        detail: sprintf(
                            'W9/S11 Violation at "%s": boundary/identity parameter "%s" is strictly forbidden in MCP arguments.',
                            $childPath,
                            $fieldName,
                        ),
                        context: ['path' => $childPath, 'field' => $fieldName],
                        httpStatusOverride: 422,
                    );
                }
            } else {
                $childPath = sprintf('%s[%d]', $path, (int) $key);
            }

            self::assertValueSafeRecursive($value, $childPath, $depth + 1);
        }
    }

    /**
     * Computes $D_1 \cap D_2 \cap D_3 \cap D_4$ narrowed tool map sorted deterministically by `ksort`.
     *
     * - $D_1$: requires `required_tariff_slot` + `required_tariff_feature`; excludes `mutate_auto` / `mutate_hitl`
     *   when account tariff status is `suspended_readonly` or `blocked_over_quota`.
     * - $D_2$: requires personal `AppSeat` (`required_app_seat`) in `userAppSeats` — zero bypass for any role.
     * - $D_3$: requires all `required_permissions` in `activeRoleCapabilities` (SingleActiveRole).
     * - $D_4$: requires `isAllowedByAgent(name)`.
     *
     * @return array<string, array<string, mixed>>
     */
    #[\NoDiscard]
    public function narrowTools(FlexMcpScopeContext $scope): array
    {
        $narrowed = [];
        foreach ($this->registry->v2Descriptors() as $name => $descriptor) {
            if ($this->isToolAllowedInNarrowing($scope, $descriptor)) {
                $narrowed[$name] = $descriptor;
            }
        }
        ksort($narrowed, SORT_STRING);

        return $narrowed;
    }

    /**
     * Authorizes a specific tool call against $D_1 \cap D_2 \cap D_3 \cap D_4$, throwing explicit
     * domain errors (`403 access.app_seat_required`, `403 access.permission_denied`, etc.) on denial.
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function authorizeToolCall(FlexMcpScopeContext $scope, string $toolName): array
    {
        $descriptor = $this->registry->v2Descriptor($toolName);
        if ($descriptor === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'mcp.tool_not_found',
                detail: sprintf('MCP tool "%s" is not registered in CanonicalToolRegistry.', $toolName),
                context: ['tool_name' => $toolName],
                httpStatusOverride: 404,
            );
        }

        // D1: AccountTariff slot + feature + readonly dunning/quota guard
        $requiredSlot = (string) $descriptor['required_tariff_slot'];
        $requiredFeature = is_string($descriptor['required_tariff_feature'] ?? null)
            ? $descriptor['required_tariff_feature']
            : null;
        if (! $scope->hasTariffSlot($requiredSlot) || ! $scope->hasTariffFeature($requiredFeature)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.tariff_required',
                detail: sprintf(
                    'MCP tool "%s" requires active tariff slot "%s"%s (D1).',
                    $toolName,
                    $requiredSlot,
                    $requiredFeature !== null ? sprintf(' and feature "%s"', $requiredFeature) : '',
                ),
                context: ['tool_name' => $toolName, 'required_tariff_slot' => $requiredSlot],
                httpStatusOverride: 403,
            );
        }

        $riskMode = (string) $descriptor['risk_mode'];
        if ($scope->isTariffReadOnly() && $riskMode !== 'read') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.account_readonly',
                detail: sprintf(
                    'Mutating MCP tool "%s" (%s) is blocked while account status is "%s" (D1).',
                    $toolName,
                    $riskMode,
                    $scope->accountTariffStatus,
                ),
                context: ['tool_name' => $toolName, 'tariff_status' => $scope->accountTariffStatus],
                httpStatusOverride: 403,
            );
        }

        // D2: Personal UserAppSeat — strictly enforced with ZERO bypass for any role (including owner)
        $requiredSeat = is_string($descriptor['required_app_seat'] ?? null) ? $descriptor['required_app_seat'] : null;
        if ($requiredSeat !== null && ! $scope->hasAppSeat($requiredSeat)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.app_seat_required',
                detail: sprintf(
                    'Actor "%s" lacks personal AppSeat "%s" required by MCP tool "%s" (D2; zero owner bypass).',
                    $scope->actorId,
                    $requiredSeat,
                    $toolName,
                ),
                context: ['tool_name' => $toolName, 'required_app_seat' => $requiredSeat],
                httpStatusOverride: 403,
            );
        }

        // D3: SingleActiveRole capabilities
        /** @var list<string> $requiredPermissions */
        $requiredPermissions = is_array($descriptor['required_permissions'] ?? null)
            ? $descriptor['required_permissions']
            : [];
        foreach ($requiredPermissions as $permission) {
            if (! $scope->hasCapability($permission)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.permission_denied',
                    detail: sprintf(
                        'Active role "%s" lacks capability "%s" required by MCP tool "%s" (D3).',
                        $scope->activeRoleId,
                        $permission,
                        $toolName,
                    ),
                    context: ['tool_name' => $toolName, 'missing_permission' => $permission],
                    httpStatusOverride: 403,
                );
            }
        }

        // D4: AgentAllowlist
        if (! $scope->isAllowedByAgent($toolName)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'mcp.tool_not_in_agent_allowlist',
                detail: sprintf('MCP tool "%s" is outside the active agent/token allowlist (D4).', $toolName),
                context: ['tool_name' => $toolName],
                httpStatusOverride: 403,
            );
        }

        return $descriptor;
    }

    /**
     * External `POST /mcp` (`tools/list`) catalog projection:
     * - Default (`pinned`): returns strictly the 8 Pinned Meta-Tools (filtered by $D_1..D_4$, `ksort`) + `domainSummary`.
     * - `full` (`FlexCrm-Mcp-Catalog-Mode: full` / N-1 `X-Mcp-Catalog-Mode: full`): deterministic cursor pagination
     *   (`pageSize = 50`, `ksort`).
     *
     * @return array{
     *   tools: list<array<string, mixed>>,
     *   domainSummary: list<array{domain: string, read: int, mutate_auto: int, mutate_hitl: int, total: int}>,
     *   nextCursor?: ?string
     * }
     */
    #[\NoDiscard]
    public function listToolsForTransport(
        FlexMcpScopeContext $scope,
        string $catalogMode = 'pinned',
        ?string $cursor = null,
        int $pageSize = self::DEFAULT_FULL_PAGE_SIZE,
    ): array {
        $narrowed = $this->narrowTools($scope);
        $domainSummary = $this->summarizeDomains($narrowed);

        if ($catalogMode !== 'full') {
            $pinnedTools = [];
            foreach (self::PINNED_META_TOOLS as $pinnedName) {
                if (isset($narrowed[$pinnedName])) {
                    $pinnedTools[] = self::toMcpToolDefinition($narrowed[$pinnedName]);
                }
            }

            return [
                'tools' => $pinnedTools,
                'domainSummary' => $domainSummary,
            ];
        }

        $effectivePageSize = max(1, min(50, $pageSize));
        $afterKey = $this->decodeCursor($cursor);
        $keys = array_keys($narrowed);
        sort($keys, SORT_STRING);

        $filteredKeys = [];
        foreach ($keys as $key) {
            if ($afterKey === null || strcmp($key, $afterKey) > 0) {
                $filteredKeys[] = $key;
            }
        }

        $pageKeys = array_slice($filteredKeys, 0, $effectivePageSize);
        $hasMore = count($filteredKeys) > $effectivePageSize;
        $nextCursor = ($hasMore && $pageKeys !== [])
            ? rtrim(strtr(base64_encode((string) end($pageKeys)), '+/', '-_'), '=')
            : null;

        $pageTools = [];
        foreach ($pageKeys as $toolKey) {
            $pageTools[] = self::toMcpToolDefinition($narrowed[$toolKey]);
        }

        return [
            'tools' => $pageTools,
            'domainSummary' => $domainSummary,
            'nextCursor' => $nextCursor,
        ];
    }

    /**
     * Searches narrowed $D_1 \cap D_2 \cap D_3 \cap D_4$ tools (`mcp_discover_tools`).
     *
     * For Anthropic (`$provider === 'anthropic'`), returns native `tool_reference` blocks.
     *
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public function discoverTools(
        FlexMcpScopeContext $scope,
        string $query,
        ?string $domain = null,
        int $limit = 10,
        string $provider = 'generic',
    ): array {
        $narrowed = $this->narrowTools($scope);
        $needle = mb_strtolower(trim($query, " \n\r\t\v"), 'UTF-8');
        $domainFilter = $domain !== null && $domain !== '' ? strtolower(trim($domain, " \n\r\t\v")) : null;
        $cappedLimit = max(1, min(25, $limit));

        $matches = [];
        foreach ($narrowed as $name => $descriptor) {
            if ((bool) ($descriptor['pinned'] ?? false)) {
                continue;
            }
            $module = strtolower((string) ($descriptor['module'] ?? ''));
            if ($domainFilter !== null && $module !== $domainFilter && ! str_starts_with($name, $domainFilter.'_')) {
                continue;
            }

            $haystack = mb_strtolower(implode(' ', [
                $name,
                (string) ($descriptor['x-flexcrm-logical-tool'] ?? ''),
                $module,
                (string) ($descriptor['description'] ?? ''),
            ]), 'UTF-8');

            if ($needle === '' || str_contains($haystack, $needle)) {
                $matches[$name] = $descriptor;
            }
        }

        ksort($matches, SORT_STRING);
        $selected = array_slice($matches, 0, $cappedLimit, true);

        $results = [];
        foreach ($selected as $name => $descriptor) {
            if (strtolower($provider) === 'anthropic') {
                $results[] = [
                    'type' => 'tool_reference',
                    'tool_name' => $name,
                ];
            } else {
                $results[] = [
                    'name' => $name,
                    'logical_tool' => $descriptor['x-flexcrm-logical-tool'],
                    'module' => $descriptor['module'],
                    'risk_mode' => $descriptor['risk_mode'],
                    'description' => $descriptor['description'],
                    'input_schema' => $descriptor['input_schema'],
                    'contract_hash' => $descriptor['contract_hash'],
                ];
            }
        }

        return $results;
    }

    /**
     * Compiles Anthropic `AgentRuntime` profile (`03 §2.1`):
     * - Full $D_1 \cap D_2 \cap D_3 \cap D_4$ catalog deterministically sorted (`ksort`).
     * - 8 Pinned Meta-Tools have `defer_loading: false`, with `cache_control: {"type": "ephemeral"}`
     *   placed on the 8th pinned tool (`office_protocol`).
     * - All other tools have `defer_loading: true`.
     *
     * @return list<array<string, mixed>>
     */
    #[\NoDiscard]
    public function compileAnthropicToolsProfile(FlexMcpScopeContext $scope): array
    {
        $narrowed = $this->narrowTools($scope);

        $pinnedMap = [];
        $deferredMap = [];
        foreach ($narrowed as $name => $descriptor) {
            if (in_array($name, self::PINNED_META_TOOLS, true) || ($descriptor['pinned'] ?? false) === true) {
                $pinnedMap[$name] = $descriptor;
            } else {
                $deferredMap[$name] = $descriptor;
            }
        }

        ksort($pinnedMap, SORT_STRING);
        ksort($deferredMap, SORT_STRING);

        $pinnedDefinitions = [];
        foreach ($pinnedMap as $descriptor) {
            $pinnedDefinitions[] = self::toMcpToolDefinition($descriptor) + [
                'defer_loading' => false,
            ];
        }

        $profile = new CacheProfile(
            profileId: 'anthropic-tools-v2',
            semantics: CacheSemantics::ExplicitBreakpoints,
            minCacheableTokens: 0,
            maxBreakpoints: 4,
            readCostBps: 1000,
            writeCostBps: 12500,
            hourlyStorageBps: 0,
            ttlSeconds: 300,
            supportsSessionAffinity: false,
            discountsToolTokens: true,
            stripPriorThinkingBlocks: true,
            preferredCodec: 'compact_markdown',
        );
        $envelope = $this->compileContextEnvelope(
            scope: $scope,
            profile: $profile,
            provider: 'anthropic',
            summaryMap: ['pinned_count' => count($pinnedDefinitions)],
            tools: $pinnedDefinitions,
            history: [],
        );

        $tools = [];
        $pinnedKeys = array_keys($pinnedMap);
        $breakpointName = in_array('office_protocol', $pinnedKeys, true)
            ? 'office_protocol'
            : ($pinnedKeys !== [] ? (string) end($pinnedKeys) : null);
        $useEphemeralBreakpoint = ($envelope->routingHints['cache_breakpoint_tools'] ?? null) === 'ephemeral';

        foreach ($pinnedMap as $name => $descriptor) {
            $entry = self::toMcpToolDefinition($descriptor) + [
                'defer_loading' => false,
            ];
            if ($useEphemeralBreakpoint && $name === $breakpointName) {
                $entry['cache_control'] = ['type' => 'ephemeral'];
            }
            $tools[] = $entry;
        }

        foreach ($deferredMap as $descriptor) {
            $tools[] = self::toMcpToolDefinition($descriptor) + [
                'defer_loading' => true,
            ];
        }

        return $tools;
    }

    /**
     * Compiles OpenAI / Google Gemini / Grok `AgentRuntime` profile (`03 §2.1`) via `knowkit/context-compilers`:
     * - Freezes `tools[]` strictly to the 8 Pinned Meta-Tools for the entire `AgentRun` lifetime.
     * - Places compact domain index inside the cacheable `developer` block (`CompactMarkdownCodec` / prefix).
     * - Appends hydrated schemas of discovered tools to the tail of `messages` without mutating prefix cache.
     *
     * @param list<array<string, mixed>> $messages
     * @param list<string> $discoveredToolNames
     * @return array{
     *   provider: string,
     *   tools: list<array<string, mixed>>,
     *   developer_block: array{role: 'developer', content: string},
     *   messages: list<array<string, mixed>>,
     *   cache_envelope: array{
     *     expected_prefix_hash: string,
     *     profile_digest: string,
     *     estimated_cached_tokens: int,
     *     estimated_uncached_tokens: int,
     *     routing_hints: array<string, string>
     *   }
     * }
     */
    #[\NoDiscard]
    public function compileFrozenPinnedProviderProfile(
        FlexMcpScopeContext $scope,
        string $provider,
        array $messages = [],
        array $discoveredToolNames = [],
    ): array {
        $narrowed = $this->narrowTools($scope);

        $frozenTools = [];
        foreach (self::PINNED_META_TOOLS as $pinnedName) {
            if (isset($narrowed[$pinnedName])) {
                $frozenTools[] = self::toMcpToolDefinition($narrowed[$pinnedName]);
            }
        }

        $summaryLines = [];
        $summaryRuleValues = [];
        foreach ($this->summarizeDomains($narrowed) as $summary) {
            $line = sprintf(
                '%s(total=%d,read=%d,auto=%d,hitl=%d)',
                $summary['domain'],
                $summary['total'],
                $summary['read'],
                $summary['mutate_auto'],
                $summary['mutate_hitl'],
            );
            $summaryLines[] = $line;
            $safeKey = 'domain.'.preg_replace('/[^a-z0-9_]/', '_', strtolower($summary['domain']));
            if (count($summaryRuleValues) < 64 && strlen($line) <= 256) {
                $summaryRuleValues[$safeKey] = $line;
            }
        }

        $codec = new CompactMarkdownCodec();
        $encodedDomains = $summaryLines !== [] ? $codec->encode($summaryLines) : '';
        $developerBlock = [
            'role' => 'developer',
            'content' => 'mcp_domains: '.implode('; ', $summaryLines).($encodedDomains !== '' ? "\n".$encodedDomains : ''),
        ];

        $tailMessages = $messages;
        $hydrated = [];
        foreach ($discoveredToolNames as $toolName) {
            if (isset($narrowed[$toolName]) && ! in_array($toolName, self::PINNED_META_TOOLS, true)) {
                $hydrated[] = self::toMcpToolDefinition($narrowed[$toolName]);
            }
        }

        if ($hydrated !== []) {
            $tailMessages[] = [
                'role' => 'user',
                'content' => '<discovered_tool_schemas>'
                    .json_encode($hydrated, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    .'</discovered_tool_schemas>',
            ];
        }

        $normalizedProvider = strtolower($provider);
        $semantics = match ($normalizedProvider) {
            'anthropic' => CacheSemantics::ExplicitBreakpoints,
            'local', 'vllm', 'sglang' => CacheSemantics::LocalRadixPrefix,
            default => CacheSemantics::ImplicitPrefix,
        };
        $profileId = preg_replace('/[^a-z0-9-]/', '-', 'provider-'.$normalizedProvider) ?: 'provider-generic';
        if (strlen($profileId) < 2) {
            $profileId = 'provider-generic';
        }

        $profile = new CacheProfile(
            profileId: substr($profileId, 0, 64),
            semantics: $semantics,
            minCacheableTokens: 0,
            maxBreakpoints: $semantics === CacheSemantics::ExplicitBreakpoints ? 4 : 0,
            readCostBps: 1000,
            writeCostBps: 10000,
            hourlyStorageBps: 0,
            ttlSeconds: 300,
            supportsSessionAffinity: false,
            discountsToolTokens: true,
            stripPriorThinkingBlocks: true,
            preferredCodec: 'compact_markdown',
        );

        $envelope = $this->compileContextEnvelope(
            scope: $scope,
            profile: $profile,
            provider: $normalizedProvider,
            summaryMap: $summaryRuleValues,
            tools: $frozenTools,
            history: $tailMessages,
        );

        return [
            'provider' => $normalizedProvider,
            'tools' => $frozenTools,
            'developer_block' => $developerBlock,
            'messages' => $tailMessages,
            'cache_envelope' => [
                'expected_prefix_hash' => $envelope->expectedPrefixHash->value,
                'profile_digest' => $envelope->targetProfileDigest->value,
                'estimated_cached_tokens' => $envelope->estimatedCachedTokens,
                'estimated_uncached_tokens' => $envelope->estimatedUncachedTokens,
                'routing_hints' => $envelope->routingHints,
            ],
        ];
    }

    /**
     * Verifies `scope->hostScopeHash` against live Redis `{authz:<account_id>}` epochs and `{ent:<accountId>}`.
     *
     * On drift:
     * - Emits `notifications/tools/list_changed` to `$mcpNotificationSink` (external MCP clients).
     * - Generates `<scope_delta>` tail message block (for `AgentRuntime` without resetting prefix cache).
     * - Throws `409 mcp.scope_epoch_stale` to immediately block execution under stale `host_scope_hash`.
     */
    public function assertLiveScopeFresh(FlexMcpScopeContext $scope): void
    {
        $inspection = $this->inspectLiveScope($scope);
        if ($inspection['fresh']) {
            return;
        }

        $notification = [
            'jsonrpc' => '2.0',
            'method' => 'notifications/tools/list_changed',
            'params' => [
                'hostScopeHash' => $inspection['live_host_scope_hash'],
            ],
        ];

        if ($this->mcpNotificationSink !== null) {
            ($this->mcpNotificationSink)($notification);
        }

        throw new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'mcp.scope_epoch_stale',
            detail: 'Live {authz:<account_id>} epoch increment invalidated host_scope_hash; tool execution blocked immediately.',
            context: [
                'provided_host_scope_hash' => $scope->hostScopeHash,
                'live_host_scope_hash' => $inspection['live_host_scope_hash'],
                'mcp_notification' => 'notifications/tools/list_changed',
                'scope_delta' => $inspection['scope_delta'],
            ],
            httpStatusOverride: 409,
        );
    }

    /**
     * Appends `<scope_delta>` to the tail of `AgentRuntime` `messages` when `{authz:<account_id>}` changes,
     * preserving system instructions and frozen/pinned tool prefix cache.
     *
     * @param list<array<string, mixed>> $messages
     * @return array{
     *   fresh: bool,
     *   live_host_scope_hash: string,
     *   mcp_notification: ?array<string, mixed>,
     *   scope_delta: ?string,
     *   messages: list<array<string, mixed>>
     * }
     */
    #[\NoDiscard]
    public function reconcileMessagesWithLiveScope(FlexMcpScopeContext $scope, array $messages): array
    {
        $inspection = $this->inspectLiveScope($scope);
        if ($inspection['fresh']) {
            return [
                'fresh' => true,
                'live_host_scope_hash' => $inspection['live_host_scope_hash'],
                'mcp_notification' => null,
                'scope_delta' => null,
                'messages' => $messages,
            ];
        }

        $notification = [
            'jsonrpc' => '2.0',
            'method' => 'notifications/tools/list_changed',
            'params' => [
                'hostScopeHash' => $inspection['live_host_scope_hash'],
            ],
        ];

        if ($this->mcpNotificationSink !== null) {
            ($this->mcpNotificationSink)($notification);
        }

        $updatedMessages = $messages;
        $updatedMessages[] = [
            'role' => 'user',
            'content' => (string) $inspection['scope_delta'],
        ];

        return [
            'fresh' => false,
            'live_host_scope_hash' => $inspection['live_host_scope_hash'],
            'mcp_notification' => $notification,
            'scope_delta' => $inspection['scope_delta'],
            'messages' => $updatedMessages,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $narrowed
     * @return list<array{domain: string, read: int, mutate_auto: int, mutate_hitl: int, total: int}>
     */
    #[\NoDiscard]
    public function summarizeDomains(array $narrowed): array
    {
        /** @var array<string, array{domain: string, read: int, mutate_auto: int, mutate_hitl: int, total: int}> $buckets */
        $buckets = [];
        foreach ($narrowed as $descriptor) {
            $domain = (string) ($descriptor['module'] ?? 'general');
            if (! isset($buckets[$domain])) {
                $buckets[$domain] = [
                    'domain' => $domain,
                    'read' => 0,
                    'mutate_auto' => 0,
                    'mutate_hitl' => 0,
                    'total' => 0,
                ];
            }

            $riskMode = (string) ($descriptor['risk_mode'] ?? 'read');
            if ($riskMode === 'mutate_hitl') {
                ++$buckets[$domain]['mutate_hitl'];
            } elseif ($riskMode === 'mutate_auto') {
                ++$buckets[$domain]['mutate_auto'];
            } else {
                ++$buckets[$domain]['read'];
            }
            ++$buckets[$domain]['total'];
        }

        ksort($buckets, SORT_STRING);

        return array_values($buckets);
    }

    /**
     * @param array<string, mixed> $descriptor
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public static function toMcpToolDefinition(array $descriptor): array
    {
        return [
            'name' => $descriptor['name'],
            'description' => $descriptor['description'],
            'inputSchema' => $descriptor['input_schema'],
            'annotations' => $descriptor['annotations'],
            '_meta' => [
                'x-flexcrm-logical-tool' => $descriptor['x-flexcrm-logical-tool'],
                'contractHash' => $descriptor['contract_hash'],
                'cacheScope' => $descriptor['cache_scope'],
                'riskMode' => $descriptor['risk_mode'],
            ],
        ];
    }

    /**
     * @return array{fresh: bool, live_host_scope_hash: string, scope_delta: ?string}
     */
    private function inspectLiveScope(FlexMcpScopeContext $scope): array
    {
        if ($this->liveAuthzEpochReader === null && $this->liveEntitlementReader === null) {
            return [
                'fresh' => true,
                'live_host_scope_hash' => $scope->hostScopeHash,
                'scope_delta' => null,
            ];
        }

        if ($this->liveAuthzEpochReader !== null) {
            $epochs = ($this->liveAuthzEpochReader)($scope->accountId, $scope->actorId);
            $livePol = self::requireLiveEpoch($epochs, 'pol');
            $liveRev = self::requireLiveEpoch($epochs, 'rev');
            $liveRol = self::requireLiveEpoch($epochs, 'rol');
            $liveSeat = self::requireLiveEpoch($epochs, 'seat');
        } else {
            $livePol = $scope->policyEpoch;
            $liveRev = $scope->revocationEpoch;
            $liveRol = $scope->roleEpoch;
            $liveSeat = $scope->appSeatEpoch;
        }

        $snapshot = $this->liveEntitlementReader !== null
            ? ($this->liveEntitlementReader)($scope->accountId)
            : null;
        $liveSeats = $scope->userAppSeats;
        if (is_array($snapshot)) {
            $rawSeats = $snapshot['user_app_seats'][$scope->actorId]
                ?? (isset($snapshot['user_app_seats']) && is_array($snapshot['user_app_seats']) && array_is_list($snapshot['user_app_seats'])
                    ? $snapshot['user_app_seats']
                    : []);
            $liveSeats = is_array($rawSeats) ? array_values(array_filter($rawSeats, is_string(...))) : [];
        }
        $liveSnapshotId = is_array($snapshot) && isset($snapshot['snapshot_id']) && is_string($snapshot['snapshot_id'])
            ? $snapshot['snapshot_id']
            : $scope->tariffSnapshotId;

        $liveHash = FlexMcpScopeContext::computeHostScopeHash(
            accountId: $scope->accountId,
            companyId: $scope->companyId,
            actorId: $scope->actorId,
            activeRoleId: $scope->activeRoleId,
            userAppSeats: $liveSeats,
            tariffSnapshotId: $liveSnapshotId,
            policyEpoch: $livePol,
            roleEpoch: $liveRol,
            appSeatEpoch: $liveSeat,
        );

        $fresh = hash_equals($scope->hostScopeHash, $liveHash) && $liveRev <= $scope->revocationEpoch;
        if ($fresh) {
            return [
                'fresh' => true,
                'live_host_scope_hash' => $liveHash,
                'scope_delta' => null,
            ];
        }

        $changedDimensions = [];
        if ($livePol !== $scope->policyEpoch) {
            $changedDimensions[] = sprintf('policy_epoch:%d->%d', $scope->policyEpoch, $livePol);
        }
        if ($liveRol !== $scope->roleEpoch) {
            $changedDimensions[] = sprintf('role_epoch:%d->%d', $scope->roleEpoch, $liveRol);
        }
        if ($liveSeat !== $scope->appSeatEpoch) {
            $changedDimensions[] = sprintf('app_seat_epoch:%d->%d', $scope->appSeatEpoch, $liveSeat);
        }
        if ($liveRev !== $scope->revocationEpoch) {
            $changedDimensions[] = sprintf('revocation_epoch:%d->%d', $scope->revocationEpoch, $liveRev);
        }
        if ($liveSnapshotId !== $scope->tariffSnapshotId) {
            $changedDimensions[] = sprintf('tariff_snapshot:%s->%s', $scope->tariffSnapshotId, $liveSnapshotId);
        }

        $removedSeats = array_values(array_diff($scope->userAppSeats, $liveSeats));
        $addedSeats = array_values(array_diff($liveSeats, $scope->userAppSeats));

        $deltaPayload = [
            'previous_host_scope_hash' => $scope->hostScopeHash,
            'live_host_scope_hash' => $liveHash,
            'changed_epochs' => $changedDimensions,
            'revoked_seats' => $removedSeats,
            'granted_seats' => $addedSeats,
        ];

        $scopeDelta = '<scope_delta>'
            .json_encode($deltaPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
            .'</scope_delta>';

        return [
            'fresh' => false,
            'live_host_scope_hash' => $liveHash,
            'scope_delta' => $scopeDelta,
        ];
    }

    /**
     * @param array<string, mixed> $descriptor
     */
    private function isToolAllowedInNarrowing(FlexMcpScopeContext $scope, array $descriptor): bool
    {
        $requiredSlot = (string) ($descriptor['required_tariff_slot'] ?? 'plan:base');
        $requiredFeature = is_string($descriptor['required_tariff_feature'] ?? null)
            ? $descriptor['required_tariff_feature']
            : null;
        if (! $scope->hasTariffSlot($requiredSlot) || ! $scope->hasTariffFeature($requiredFeature)) {
            return false;
        }

        $riskMode = (string) ($descriptor['risk_mode'] ?? 'read');
        if ($scope->isTariffReadOnly() && $riskMode !== 'read') {
            return false;
        }

        $requiredSeat = is_string($descriptor['required_app_seat'] ?? null)
            ? $descriptor['required_app_seat']
            : null;
        if (! $scope->hasAppSeat($requiredSeat)) {
            return false;
        }

        /** @var list<string> $permissions */
        $permissions = is_array($descriptor['required_permissions'] ?? null)
            ? $descriptor['required_permissions']
            : [];
        foreach ($permissions as $permission) {
            if (! $scope->hasCapability($permission)) {
                return false;
            }
        }

        return $scope->isAllowedByAgent((string) $descriptor['name']);
    }

    /**
     * @param array<string, mixed> $epochs
     */
    private static function requireLiveEpoch(array $epochs, string $key): int
    {
        $value = $epochs[$key] ?? null;
        if (! is_int($value)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'mcp.scope_epoch_stale',
                detail: 'Live {authz:<account_id>} epoch proof is incomplete; refusing to reuse the caller epoch.',
                context: ['missing_epoch' => $key],
                httpStatusOverride: 409,
            );
        }

        return $value;
    }

    private function decodeCursor(?string $cursor): ?string
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }

        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        if (! is_string($decoded) || $decoded === '' || preg_match(CanonicalToolRegistry::TOOL_NAME_PATTERN, $decoded) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_cursor',
                detail: 'Malformed tools/list pagination cursor.',
                httpStatusOverride: 400,
            );
        }

        return $decoded;
    }

    private static function assertValueSafeRecursive(mixed $value, string $path, int $depth): void
    {
        if (is_float($value)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.float_argument_forbidden',
                detail: sprintf(
                    'W9/S11 Violation at "%s": IEEE-754 float values are strictly forbidden in MCP arguments; use integer minor units or string decimal.',
                    $path,
                ),
                context: ['path' => $path],
                httpStatusOverride: 422,
            );
        }

        if ($value instanceof stdClass) {
            self::assertBoundaryFreeRecursive(get_object_vars($value), $path, $depth);

            return;
        }

        if (is_array($value)) {
            self::assertBoundaryFreeRecursive($value, $path, $depth);
        }
    }

    private static function isForbiddenBoundaryKey(string $key): bool
    {
        $normalized = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $key));

        return in_array($normalized, self::NORMALIZED_BOUNDARY_KEYS, true);
    }

    /**
     * @param array<string, string|int|bool> $summaryMap
     * @param list<array<string, mixed>> $tools
     * @param list<array<string, mixed>> $history
     */
    private function compileContextEnvelope(
        FlexMcpScopeContext $scope,
        CacheProfile $profile,
        string $provider,
        array $summaryMap,
        array $tools,
        array $history,
    ): CompiledContextEnvelope {
        $tenantUlid = self::idToUlid($scope->accountId);
        $kbUlid = self::idToUlid($scope->companyId);
        $actorUlid = self::idToUlid($scope->actorId);

        $knowKitScope = new Scope(
            tenantId: new TenantId($tenantUlid),
            kbId: new KbId($kbUlid),
            actorId: new ActorId($actorUlid),
            purpose: 'mcp.discovery',
            policyEpoch: new Decimal((string) max(0, $scope->policyEpoch)),
            hostScopeHash: new Sha256($scope->hostScopeHash),
        );

        $directiveUlid = self::idToUlid('directive:'.$provider);
        $budget = new LayerBudgetPolicy(0, 8192, 65536, 1000, ResolutionTier::R1Digest, ResolutionTier::R0Outline);
        $nodes = [
            new LayerNode(
                layerId: new LayerId('l0.mcp_directive'),
                dependsOnLayerIds: [],
                trustTier: TrustTier::TrustedDirective,
                deliveryMode: DeliveryMode::PinnedPrefix,
                mergeStrategy: MergeStrategy::ImmutableSeal,
                disclosureMode: DisclosureMode::SummaryOnly,
                lockedKeys: ['provider'],
                ruleValues: new JsonObject(['provider' => substr($provider, 0, 64)]),
                denySelectors: [],
                budget: $budget,
                backing: LayerBacking::directive(
                    new Ulid($directiveUlid),
                    new Sha256(hash('sha256', 'mcp.directive.'.$provider)),
                ),
            ),
            new LayerNode(
                layerId: new LayerId('l1.mcp_domains'),
                dependsOnLayerIds: [],
                trustTier: TrustTier::CuratedReference,
                deliveryMode: DeliveryMode::PinnedPrefix,
                mergeStrategy: MergeStrategy::OverrideAllowed,
                disclosureMode: DisclosureMode::SummaryOnly,
                lockedKeys: [],
                ruleValues: new JsonObject($summaryMap !== [] ? $summaryMap : ['domains' => 'none']),
                denySelectors: [],
                budget: $budget,
                backing: LayerBacking::catalogMount(
                    new Ulid(self::idToUlid('catalog:'.$scope->accountId)),
                    new TenantId($tenantUlid),
                    new Sha256($scope->hostScopeHash),
                ),
            ),
        ];

        $prefixDigest = new Fingerprint(hash('sha256', $scope->hostScopeHash.'|'.$provider));
        $stack = new ResolvedLayerStack(
            tenantId: new TenantId($tenantUlid),
            stackId: new Ulid(self::idToUlid('stack:'.$scope->accountId)),
            nodes: $nodes,
            lockedKeyOwners: [],
            effectiveDenySelectors: [],
            staticPrefixDigest: $prefixDigest,
            sessionPrefixDigest: $prefixDigest,
            stackDigest: $prefixDigest,
        );

        $schemaId = 'urn:knowkit:schema:evidence-set:1.0';
        $validator = new ContractValidator(new SchemaSet([
            $schemaId => new JsonObject([
                '$schema' => SchemaSet::DIALECT,
                '$id' => $schemaId,
                'type' => 'object',
            ]),
        ]));
        $evidenceBase = new JsonObject([
            'schemaVersion' => 'evidence-set:1',
            'usageId' => self::idToUlid('usage:'.$scope->accountId),
            'tenantId' => $tenantUlid,
            'selectionId' => self::idToUlid('selection:'.$scope->accountId),
            'disclosureAttemptId' => self::idToUlid('disclosure:'.$scope->accountId),
            'hostScopeHash' => $scope->hostScopeHash,
            'snapshotRef' => new JsonObject([
                'tenantId' => $tenantUlid,
                'snapshotId' => self::idToUlid('snapshot:'.$scope->tariffSnapshotId),
            ]),
            'totalBytes' => 0,
            'fragments' => [],
        ]);
        $evidence = new EvidenceSet(
            $evidenceBase->with('evidenceSetDigest', HashDomain::EvidenceSet->digest($evidenceBase)),
            $validator,
        );

        return $this->promptCacheCompiler->compile(
            scope: $knowKitScope,
            stack: $stack,
            evidence: $evidence,
            profile: $profile,
            history: $history,
            tools: $tools,
        );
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
}
