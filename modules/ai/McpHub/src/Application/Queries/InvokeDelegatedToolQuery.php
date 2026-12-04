<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Queries;

use Closure;
use FlexChassis\Kernel\Json\DuplicateJsonKeyException;
use FlexChassis\Kernel\Json\JsonObject;
use FlexChassis\Kernel\Json\StreamingJsonLexer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use JsonException;

final readonly class InvokeDelegatedToolInput
{
    public function __construct(
        public string $toolName,
        public string $argumentsJson = '{}',
        public ?string $approvalTicket = null,
        public bool $explicitTaintAck = false,
    ) {}
}

final readonly class InvokeDelegatedToolOutput
{
    public function __construct(
        public string $toolName,
        public string $resultType,
        public string $structuredContentJson,
        public ?string $confirmationGateId = null,
    ) {}
}

#[Operation(
    id: 'mcp.catalog.invoke_tool',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Invoke discovered MCP tool through DynamicToolsetCatalog, BoundaryGuard, TaintGate, and ConfirmationGate (mcp.invoke_tool)',
)]
#[ExposeMcp(
    name: 'mcp_invoke_tool',
    description: 'Invoke a discovered MCP tool through DynamicToolsetCatalog, BoundaryGuard, TaintGate, and ConfirmationGate.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: false,
    openWorldHint: false,
    pinnedDiscovery: true,
)]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
#[RequiresPermission('ai.mcp.discover')]
final readonly class InvokeDelegatedToolQuery
{
    public const string LOGICAL_TOOL = 'mcp.invoke_tool';

    /**
     * @param ?Closure(OperationContext): FlexMcpScopeContext $scopeResolver
     */
    public function __construct(
        private WireOperationMcpExecutor $executor,
        private ?Closure $scopeResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(InvokeDelegatedToolInput $input, OperationContext $ctx): InvokeDelegatedToolOutput
    {
        $scope = $this->resolveScope($ctx);
        $nowNs = max(0, $ctx->deadlineMonotonicNs - 2_000_000_000);

        return $this->executeWithScope($input, $scope, $ctx->deadlineMonotonicNs, $nowNs);
    }

    #[\NoDiscard]
    public function executeWithScope(
        InvokeDelegatedToolInput $input,
        FlexMcpScopeContext $scope,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): InvokeDelegatedToolOutput {
        try {
            $scanned = StreamingJsonLexer::scan($input->argumentsJson, false);
        } catch (DuplicateJsonKeyException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.duplicate_json_key',
                detail: 'Duplicate JSON key in mcp_invoke_tool argumentsJson is strictly forbidden (S02).',
                httpStatusOverride: 400,
                previous: $exception,
            );
        } catch (JsonException $exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_json',
                detail: 'Malformed JSON in mcp_invoke_tool argumentsJson.',
                httpStatusOverride: 400,
                previous: $exception,
            );
        }

        if (! $scanned instanceof JsonObject) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'mcp.invalid_params',
                detail: 'mcp_invoke_tool argumentsJson must be a JSON object.',
                httpStatusOverride: 400,
            );
        }

        /** @var array<string, mixed> $decodedArgs */
        $decodedArgs = json_decode($input->argumentsJson, true, 64, JSON_THROW_ON_ERROR);

        $result = $this->executor->execute(
            scope: $scope,
            toolName: $input->toolName,
            rawArguments: $decodedArgs,
            deadlineMonotonicNs: $deadlineMonotonicNs,
            nowMonotonicNs: $nowMonotonicNs,
            approvalTicket: $input->approvalTicket,
            explicitTaintAck: $input->explicitTaintAck,
            delegationDepth: 1,
        );

        $structured = is_array($result['structuredContent'] ?? null) ? $result['structuredContent'] : [];
        $gateId = isset($structured['gate_id']) && is_string($structured['gate_id']) && $structured['gate_id'] !== ''
            ? $structured['gate_id']
            : null;

        return new InvokeDelegatedToolOutput(
            toolName: $input->toolName,
            resultType: (string) ($result['resultType'] ?? 'complete'),
            structuredContentJson: json_encode($structured, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            confirmationGateId: $gateId,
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
