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

final readonly class ListMcpDomainsInput
{
    public function __construct(
        public bool $includeEmpty = false,
    ) {}
}

final readonly class McpDomainCounterOutput
{
    public function __construct(
        public string $domain,
        public int $readCount,
        public int $mutateAutoCount,
        public int $mutateHitlCount,
        public int $totalCount,
    ) {}
}

final readonly class ListMcpDomainsOutput
{
    /**
     * @param list<McpDomainCounterOutput> $domains
     */
    public function __construct(
        public string $logicalTool,
        public array $domains,
    ) {}
}

#[Operation(
    id: 'mcp.catalog.list_domains',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List authorized MCP domains and Read / Mutate Auto / Mutate HITL tool counts (mcp.list_domains)',
)]
#[ExposeMcp(
    name: 'mcp_list_domains',
    description: 'Return compact domain/module summary and Read/Mutate Auto/Mutate HITL counts narrowed by active entitlements and role.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
    pinnedDiscovery: true,
)]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
#[RequiresPermission('ai.mcp.discover')]
final readonly class ListMcpDomainsQuery
{
    public const string LOGICAL_TOOL = 'mcp.list_domains';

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
    public function execute(ListMcpDomainsInput $input, OperationContext $ctx): ListMcpDomainsOutput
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
    public function executeWithScope(ListMcpDomainsInput $input, FlexMcpScopeContext $scope): ListMcpDomainsOutput
    {
        $this->catalog->assertLiveScopeFresh($scope);
        $narrowed = $this->catalog->narrowTools($scope);

        $domains = [];
        foreach ($this->catalog->summarizeDomains($narrowed) as $row) {
            if (! $input->includeEmpty && $row['total'] === 0) {
                continue;
            }
            $domains[] = new McpDomainCounterOutput(
                domain: $row['domain'],
                readCount: $row['read'],
                mutateAutoCount: $row['mutate_auto'],
                mutateHitlCount: $row['mutate_hitl'],
                totalCount: $row['total'],
            );
        }

        return new ListMcpDomainsOutput(
            logicalTool: self::LOGICAL_TOOL,
            domains: $domains,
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
