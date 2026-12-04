<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Queries;

use Closure;
use FlexCrm\Modules\McpHub\Application\Services\DynamicToolsetCatalog;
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
     */
    public function __construct(
        private DynamicToolsetCatalog $catalog,
        private ?Closure $scopeResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(ListMcpDomainsInput $input, OperationContext $ctx): ListMcpDomainsOutput
    {
        $scope = $this->resolveScope($ctx);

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
        if ($this->scopeResolver !== null) {
            return ($this->scopeResolver)($ctx);
        }

        $accountId = $ctx->accountId->value;
        $companyId = $ctx->activeCompanyId?->value ?? ($ctx->visibleCompanyIds[0] ?? $accountId);
        $actorId = $ctx->actorUserId->value;
        $roleId = $ctx->activeRoleId?->value ?? $actorId;
        $hash = FlexMcpScopeContext::computeHostScopeHash(
            accountId: $accountId,
            companyId: $companyId,
            actorId: $actorId,
            activeRoleId: $roleId,
            userAppSeats: [],
            tariffSnapshotId: 'snap_ctx',
            policyEpoch: $ctx->policyEpoch,
            roleEpoch: 1,
            appSeatEpoch: 1,
        );

        return new FlexMcpScopeContext(
            accountId: $accountId,
            tenantDbName: 'acc_'.substr(str_replace('-', '', $accountId), 0, 16),
            companyId: $companyId,
            actorId: $actorId,
            activeRoleId: $roleId,
            accountTariffSlots: $ctx->licensedAppSlots,
            accountTariffFeatures: ['ai.mcp.enabled'],
            userAppSeats: [],
            activeRoleCapabilities: ['ai.mcp.discover'],
            agentAllowlist: null,
            revocationEpoch: 1,
            policyEpoch: $ctx->policyEpoch,
            roleEpoch: 1,
            appSeatEpoch: 1,
            tariffSnapshotId: 'snap_ctx',
            hostScopeHash: $hash,
            authTransport: 'ed25519_assertion',
        );
    }
}
