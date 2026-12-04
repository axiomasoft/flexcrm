<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Actions;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\AgentRuntime\Application\Services\ConfirmationGate;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class CancelAgentRunInput
{
    public function __construct(
        public string $runId,
        public string $reason = 'actor_requested',
        public ?string $approvalTicket = null,
        public ?string $gateId = null,
    ) {}
}

final readonly class CancelAgentRunOutput
{
    public function __construct(
        public string $runId,
        public string $status,
        public bool $killSwitchActivated,
        public ?string $gateId = null,
        public ?string $payloadJcsHash = null,
    ) {}
}

#[Operation(
    id: 'agents.runs.cancel',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: false,
    summary: 'Cancel an active AgentRuntime run and activate per-run kill-switch under 2-phase HITL ConfirmationGate (agents.cancel_run)',
)]
#[ExposeMcp(
    name: 'agents_cancel_run',
    description: 'Cancel a running AgentRuntime execution and activate its Redis kill-switch under 2-phase HITL ConfirmationGate.',
    readOnlyHint: false,
    destructiveHint: true,
    idempotentHint: true,
    openWorldHint: false,
    pinnedDiscovery: false,
)]
#[RequiresEntitlement(featureKey: 'ai.agents.enabled', appSlot: 'plan:base')]
#[RequiresPermission('agents.run.cancel')]
final readonly class CancelAgentRunAction
{
    public const string LOGICAL_TOOL = 'agents.cancel_run';
    public const string MCP_TOOL_NAME = 'agents_cancel_run';

    /**
     * @param Closure(string, string, string, string, array<string, mixed>, string): array<string, mixed> $confirmationGateCreator
     *        `(string $accountId, string $companyId, string $actorId, string $toolName, array $args, string $payloadJcsHash): array`
     * @param Closure(string, string, string, string): bool $confirmationGateVerifier
     *        `(string $accountId, string $companyId, string $gateId, string $approvalTicket): bool`
     * @param Closure(string, string, string): void $killSwitchActivator
     *        `(string $accountId, string $runId, string $reason): void`
     * @param Closure(string, string, string, string): void $runCanceller
     *        `(string $accountId, string $companyId, string $runId, string $reason): void`
     */
    public function __construct(
        private Closure $confirmationGateCreator,
        private Closure $confirmationGateVerifier,
        private Closure $killSwitchActivator,
        private Closure $runCanceller,
    ) {}

    #[\NoDiscard]
    public function execute(CancelAgentRunInput $input, OperationContext $ctx): CancelAgentRunOutput
    {
        $runId = ConfirmationGate::trimSafe($input->runId);
        $reason = ConfirmationGate::trimSafe($input->reason);
        if ($runId === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_run_id',
                detail: 'run_id must be a non-empty identifier.',
                httpStatusOverride: 422,
            );
        }
        if ($reason === '') {
            $reason = 'actor_requested';
        }

        $accountId = $ctx->accountId->value;
        $companyId = $ctx->activeCompanyId?->value ?? ($ctx->visibleCompanyIds[0] ?? null);
        if ($companyId === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.company_scope_required',
                detail: 'Active company scope is required to cancel an AgentRuntime run (S11).',
                httpStatusOverride: 403,
            );
        }

        $canonicalArgs = [
            'run_id' => $runId,
            'reason' => $reason,
        ];
        $expectedAt1Hash = ConfirmationGate::computePayloadJcsHash(
            accountId: $accountId,
            companyId: $companyId,
            tool: self::MCP_TOOL_NAME,
            args: $canonicalArgs,
            entityId: $runId,
            expectedVersion: null,
        );

        // CF-19: NEVER conflate $ctx->idempotencyKey with ConfirmationGate approvalTicket
        if ($input->approvalTicket === null || $input->approvalTicket === '') {
            $gate = ($this->confirmationGateCreator)(
                $accountId,
                $companyId,
                $ctx->actorUserId->value,
                self::MCP_TOOL_NAME,
                $canonicalArgs,
                $expectedAt1Hash,
            );

            return new CancelAgentRunOutput(
                runId: $runId,
                status: 'awaiting_human_approval',
                killSwitchActivated: false,
                gateId: is_string($gate['gate_id'] ?? null) ? $gate['gate_id'] : null,
                payloadJcsHash: is_string($gate['payload_jcs_hash'] ?? null) ? $gate['payload_jcs_hash'] : $expectedAt1Hash,
            );
        }

        if (! hash_equals($expectedAt1Hash, $input->approvalTicket)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.confirmation_gate_invalid',
                detail: 'Submitted approvalTicket does not match RFC 8785 JCS SHA-256 hash of (agents_cancel_run, arguments).',
                httpStatusOverride: 403,
            );
        }

        $gateId = $input->gateId !== null ? ConfirmationGate::trimSafe($input->gateId) : '';
        if ($gateId === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.confirmation_gate_required',
                detail: 'Confirmed gate_id is required alongside approvalTicket for agents_cancel_run.',
                httpStatusOverride: 403,
            );
        }

        $verified = ($this->confirmationGateVerifier)($accountId, $companyId, $gateId, $input->approvalTicket);
        if (! $verified) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.confirmation_gate_invalid',
                detail: sprintf('ConfirmationGate "%s" approval verification failed for agents_cancel_run.', $gateId),
                httpStatusOverride: 403,
            );
        }

        ($this->killSwitchActivator)($accountId, $runId, $reason);
        ($this->runCanceller)($accountId, $companyId, $runId, $reason);

        return new CancelAgentRunOutput(
            runId: $runId,
            status: 'cancelled',
            killSwitchActivated: true,
            gateId: $gateId,
            payloadJcsHash: $expectedAt1Hash,
        );
    }
}
