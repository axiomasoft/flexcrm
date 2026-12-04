<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class DiscoverToolsInput
{
    public function __construct(
        public string $query,
        public ?string $domain = null,
        public int $limit = 10,
        public string $provider = 'generic',
    ) {}
}

final readonly class DiscoveredToolItemOutput
{
    public function __construct(
        public string $toolName,
        public string $logicalTool,
        public string $module,
        public string $riskMode,
        public string $description,
        public string $contractHash,
    ) {}
}

final readonly class DiscoverToolsOutput
{
    /**
     * @param list<DiscoveredToolItemOutput> $tools
     * @param list<string> $anthropicToolReferences
     */
    public function __construct(
        public string $logicalTool,
        public array $tools,
        public array $anthropicToolReferences = [],
    ) {}
}

#[Operation(
    id: 'mcp.catalog.discover_tools',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Search authorized MCP tools within D1..D4 narrowed catalog (mcp.discover_tools)',
)]
#[ExposeMcp(
    name: 'mcp_discover_tools',
    description: 'Search relevant MCP tools inside the narrowed D1..D4 catalog by query and domain.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
    pinnedDiscovery: true,
)]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
#[RequiresPermission('ai.mcp.discover')]
final readonly class DiscoverToolsQuery
{
    public const string LOGICAL_TOOL = 'mcp.discover_tools';

    /**
     * @param ?Closure(OperationContext): FlexMcpScopeContext $scopeResolver
     * @param ?Closure(): int $monotonicClock
     */
    public function __construct(
        private DynamicToolsetCatalog $catalog,
        private ?Closure $scopeResolver = null,
        private ?Closure $monotonicClock = null,
    ) {}

    #[\NoDiscard]
    public function execute(DiscoverToolsInput $input, OperationContext $ctx): DiscoverToolsOutput
    {
        $scope = $this->resolveScope($ctx);
        $nowNs = $this->monotonicClock !== null ? (int) ($this->monotonicClock)() : (int) hrtime(true);
        $remainingMs = $ctx->remainingBudgetMs(max(0, $nowNs));
        if ($remainingMs < WireOperationMcpExecutor::MIN_WIRE_DEADLINE_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'wire.deadline_exceeded',
                detail: sprintf('Monotonic WireDeadlineBudget (%dms) is below minimum %dms (S03).', $remainingMs, WireOperationMcpExecutor::MIN_WIRE_DEADLINE_MS),
                httpStatusOverride: 504,
            );
        }

        return $this->executeWithScope($input, $scope);
    }

    #[\NoDiscard]
    public function executeWithScope(DiscoverToolsInput $input, FlexMcpScopeContext $scope): DiscoverToolsOutput
    {
        $this->catalog->assertLiveScopeFresh($scope);

        if (strtolower($input->provider) === 'anthropic') {
            $refs = $this->catalog->discoverTools($scope, $input->query, $input->domain, $input->limit, 'anthropic');
            $names = [];
            foreach ($refs as $ref) {
                if (isset($ref['tool_name']) && is_string($ref['tool_name'])) {
                    $names[] = $ref['tool_name'];
                }
            }

            return new DiscoverToolsOutput(
                logicalTool: self::LOGICAL_TOOL,
                tools: [],
                anthropicToolReferences: $names,
            );
        }

        $matches = $this->catalog->discoverTools($scope, $input->query, $input->domain, $input->limit, 'generic');
        $items = [];
        foreach ($matches as $match) {
            $items[] = new DiscoveredToolItemOutput(
                toolName: (string) ($match['name'] ?? ''),
                logicalTool: (string) ($match['logical_tool'] ?? ''),
                module: (string) ($match['module'] ?? ''),
                riskMode: (string) ($match['risk_mode'] ?? 'read'),
                description: (string) ($match['description'] ?? ''),
                contractHash: (string) ($match['contract_hash'] ?? ''),
            );
        }

        return new DiscoverToolsOutput(
            logicalTool: self::LOGICAL_TOOL,
            tools: $items,
            anthropicToolReferences: [],
        );
    }

    private function resolveScope(OperationContext $ctx): FlexMcpScopeContext
    {
        if ($this->scopeResolver === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.scope_context_required',
                detail: sprintf('%s::execute() requires an authoritative FlexMcpScopeContext resolver (fail-closed S08/S11).', self::class),
                httpStatusOverride: 401,
            );
        }

        $scope = ($this->scopeResolver)($ctx);
        if ($scope->accountId !== $ctx->accountId->value || $scope->actorId !== $ctx->actorUserId->value) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'mcp.scope_context_mismatch',
                detail: 'Resolved FlexMcpScopeContext does not match OperationContext boundary identity.',
                httpStatusOverride: 403,
            );
        }

        return $scope;
    }
}
