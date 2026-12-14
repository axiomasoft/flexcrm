<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\McpHub\Application\Services\AifinaFederationResponseVerifier;
use FlexCrm\Modules\McpHub\Application\Services\CanonicalToolRegistry;
use FlexCrm\Modules\McpHub\Application\Services\WireOperationMcpExecutor;
use FlexCrm\Modules\McpHub\Domain\Context\FlexMcpScopeContext;
use FlexCrm\Modules\McpHub\Infrastructure\StrictJsonLexicalGuard;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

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
     * @param ?Closure(): int $monotonicClock
     */
    public function __construct(
        private WireOperationMcpExecutor $executor,
        private ?Closure $scopeResolver = null,
        private ?Closure $monotonicClock = null,
    ) {}

    #[\NoDiscard]
    public function execute(InvokeDelegatedToolInput $input, OperationContext $ctx): InvokeDelegatedToolOutput
    {
        $scope = $this->resolveScope($ctx, $input->toolName);
        $nowNs = $this->monotonicClock !== null ? (int) ($this->monotonicClock)() : (int) hrtime(true);

        return $this->executeWithScope($input, $scope, $ctx->deadlineMonotonicNs, max(0, $nowNs));
    }

    #[\NoDiscard]
    public function executeWithScope(
        InvokeDelegatedToolInput $input,
        FlexMcpScopeContext $scope,
        int $deadlineMonotonicNs,
        int $nowMonotonicNs,
    ): InvokeDelegatedToolOutput {
        $decodedArgs = StrictJsonLexicalGuard::decodeStrictObject($input->argumentsJson);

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

        $canonicalSingleText = WireOperationMcpExecutor::extractSingleCanonicalText($result);
        if ($canonicalSingleText !== null) {
            return new InvokeDelegatedToolOutput(
                toolName: $input->toolName,
                resultType: (string) ($result['resultType'] ?? 'complete'),
                structuredContentJson: $canonicalSingleText,
                confirmationGateId: null,
            );
        }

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

    private function resolveScope(OperationContext $ctx, string $targetToolName): FlexMcpScopeContext
    {
        if ($this->scopeResolver === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'mcp.scope_context_required',
                detail: sprintf('%s::execute() requires an authoritative FlexMcpScopeContext resolver (fail-closed S08/S11).', self::class),
                httpStatusOverride: 401,
            );
        }

        if (($targetToolName === AifinaFederationResponseVerifier::F01_REMOTE_NAME
                || isset(CanonicalToolRegistry::AIFINA_FEDERATION_TOOL_NAME_MAP[$targetToolName])
                || str_starts_with($targetToolName, 'aifina_'))
            && ! $ctx->hasLicensedAppSlot('app:accounting')) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.tariff_required',
                detail: sprintf(
                    'OperationContext lacks verified licensed app slot "app:accounting" required for delegated tool "%s" (fail-closed S11).',
                    $targetToolName,
                ),
                httpStatusOverride: 403,
            );
        }

        $scope = ($this->scopeResolver)($ctx);
        if ($ctx->activeCompanyId === null
            || $ctx->activeRoleId === null
            || $scope->accountId !== $ctx->accountId->value
            || $scope->companyId !== $ctx->activeCompanyId->value
            || ! in_array($scope->companyId, $ctx->visibleCompanyIds, true)
            || $scope->actorId !== $ctx->actorUserId->value
            || $scope->activeRoleId !== $ctx->activeRoleId->value
            || $scope->policyEpoch !== $ctx->policyEpoch
            || array_diff($scope->accountTariffSlots, $ctx->licensedAppSlots) !== []) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'mcp.scope_context_mismatch',
                detail: 'Resolved FlexMcpScopeContext does not match OperationContext boundary identity, policy epoch, or verified licensed app slots.',
                httpStatusOverride: 403,
            );
        }

        return $scope;
    }
}
