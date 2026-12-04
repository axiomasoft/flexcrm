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

final readonly class DescribeToolInput
{
    public function __construct(
        public string $toolName,
    ) {}
}

final readonly class DescribeToolOutput
{
    public function __construct(
        public string $toolName,
        public string $logicalTool,
        public string $description,
        public string $riskMode,
        public string $confirmationMode,
        public ?int $confirmationTtlSeconds,
        public bool $fourEyesRequired,
        public string $inputSchemaJson,
        public string $outputSchemaJson,
        public string $contractHash,
    ) {}
}

#[Operation(
    id: 'mcp.catalog.describe_tool',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Return full JSON Schema 2020-12 and HITL policy for an authorized MCP tool (mcp.describe_tool)',
)]
#[ExposeMcp(
    name: 'mcp_describe_tool',
    description: 'Return full JSON Schema 2020-12 input/output contracts and HITL policy for an authorized MCP tool.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
    pinnedDiscovery: true,
)]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
#[RequiresPermission('ai.mcp.discover')]
final readonly class DescribeToolQuery
{
    public const string LOGICAL_TOOL = 'mcp.describe_tool';

    /**
     * @param ?Closure(OperationContext): FlexMcpScopeContext $scopeResolver
     */
    public function __construct(
        private DynamicToolsetCatalog $catalog,
        private ?Closure $scopeResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(DescribeToolInput $input, OperationContext $ctx): DescribeToolOutput
    {
        $scope = $this->resolveScope($ctx);

        return $this->executeWithScope($input, $scope);
    }

    #[\NoDiscard]
    public function executeWithScope(DescribeToolInput $input, FlexMcpScopeContext $scope): DescribeToolOutput
    {
        $this->catalog->assertLiveScopeFresh($scope);
        $descriptor = $this->catalog->authorizeToolCall($scope, $input->toolName);
        /** @var array<string, mixed> $policy */
        $policy = is_array($descriptor['confirmation_policy'] ?? null) ? $descriptor['confirmation_policy'] : [];

        return new DescribeToolOutput(
            toolName: (string) $descriptor['name'],
            logicalTool: (string) $descriptor['x-flexcrm-logical-tool'],
            description: (string) $descriptor['description'],
            riskMode: (string) $descriptor['risk_mode'],
            confirmationMode: (string) ($policy['mode'] ?? 'none'),
            confirmationTtlSeconds: is_int($policy['ttl_seconds'] ?? null) ? $policy['ttl_seconds'] : null,
            fourEyesRequired: (bool) ($policy['four_eyes_required'] ?? false),
            inputSchemaJson: json_encode($descriptor['input_schema'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            outputSchemaJson: json_encode($descriptor['output_schema'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            contractHash: (string) $descriptor['contract_hash'],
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
