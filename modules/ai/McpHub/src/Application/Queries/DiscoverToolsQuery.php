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
     */
    public function __construct(
        private DynamicToolsetCatalog $catalog,
        private ?Closure $scopeResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(DiscoverToolsInput $input, OperationContext $ctx): DiscoverToolsOutput
    {
        $scope = $this->resolveScope($ctx);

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
