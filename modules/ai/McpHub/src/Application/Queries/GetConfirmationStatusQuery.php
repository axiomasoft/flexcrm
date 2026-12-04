<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Application\Queries;

use Closure;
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

final readonly class GetConfirmationStatusInput
{
    public function __construct(
        public string $gateId,
    ) {}
}

final readonly class GetConfirmationStatusOutput
{
    public function __construct(
        public string $gateId,
        public string $status,
        public int $remainingTtlSeconds,
        public string $toolName,
        public ?string $outcomeJson = null,
    ) {}
}

#[Operation(
    id: 'mcp.hitl.get_confirmation_status',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Read 2-phase ConfirmationGate status, remaining TTL, and outcome without state mutation (mcp.confirmation_status)',
)]
#[ExposeMcp(
    name: 'mcp_confirmation_status',
    description: 'Inspect 2-phase ConfirmationGate status, remaining TTL, and outcome by gate_id without mutating state.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
    pinnedDiscovery: true,
)]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
#[RequiresPermission('ai.mcp.discover')]
final readonly class GetConfirmationStatusQuery
{
    public const string LOGICAL_TOOL = 'mcp.confirmation_status';

    /**
     * @param Closure(FlexMcpScopeContext, string): ?array<string, mixed> $gateReader
     *        Fail-closed required reader backed by `AgentRuntime\Application\Services\ConfirmationGate::getGateStatus()`.
     * @param ?Closure(OperationContext): FlexMcpScopeContext $scopeResolver
     * @param ?Closure(): int $monotonicClock
     */
    public function __construct(
        private Closure $gateReader,
        private ?Closure $scopeResolver = null,
        private ?Closure $monotonicClock = null,
    ) {}

    /**
     * Adapts `ConfirmationGate::getGateStatus(string $accountId, string $companyId, string $gateId)`
     * without introducing a cross-module internal dependency (`modules-ai.yaml`).
     *
     * @param Closure(string, string, string): ?array<string, mixed> $confirmationGateStatusReader
     * @param ?Closure(OperationContext): FlexMcpScopeContext $scopeResolver
     */
    #[\NoDiscard]
    public static function fromConfirmationGateStatusReader(
        Closure $confirmationGateStatusReader,
        ?Closure $scopeResolver = null,
    ): self {
        return new self(
            gateReader: static fn (FlexMcpScopeContext $scope, string $gateId): ?array => $confirmationGateStatusReader(
                $scope->accountId,
                $scope->companyId,
                $gateId,
            ),
            scopeResolver: $scopeResolver,
        );
    }

    #[\NoDiscard]
    public function execute(GetConfirmationStatusInput $input, OperationContext $ctx): GetConfirmationStatusOutput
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
    public function executeWithScope(
        GetConfirmationStatusInput $input,
        FlexMcpScopeContext $scope,
    ): GetConfirmationStatusOutput {
        $gateId = trim($input->gateId, " \n\r\t\v");
        if ($gateId === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.confirmation_gate_id_invalid',
                detail: 'ConfirmationGate gate_id must not be empty.',
                httpStatusOverride: 422,
            );
        }

        $gate = ($this->gateReader)($scope, $gateId);
        if ($gate === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'ai.confirmation_gate_not_found',
                detail: sprintf('ConfirmationGate "%s" was not found.', $gateId),
                httpStatusOverride: 404,
            );
        }

        $outcomeJson = isset($gate['outcome']) && is_array($gate['outcome'])
            ? json_encode($gate['outcome'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;

        return new GetConfirmationStatusOutput(
            gateId: (string) ($gate['gate_id'] ?? $gateId),
            status: (string) ($gate['status'] ?? 'pending'),
            remainingTtlSeconds: isset($gate['remaining_ttl_seconds']) ? max(0, (int) $gate['remaining_ttl_seconds']) : 0,
            toolName: (string) ($gate['tool_name'] ?? ''),
            outcomeJson: $outcomeJson,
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
