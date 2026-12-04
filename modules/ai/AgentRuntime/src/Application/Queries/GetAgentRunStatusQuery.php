<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetAgentRunStatusInput
{
    public function __construct(
        public string $runId,
    ) {}
}

final readonly class GetAgentRunStatusOutput
{
    public function __construct(
        public string $runId,
        public string $status,
        public int $currentStep,
        public int $maxSteps,
        public bool $killSwitched,
        public ?string $terminalCode = null,
        public ?string $reverbChannel = null,
    ) {}
}

#[Operation(
    id: 'agents.runs.get_status',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Read asynchronous AgentRuntime run status, step count, and kill-switch state (agents.get_run_status)',
)]
#[ExposeMcp(
    name: 'agents_get_run_status',
    description: 'Inspect current AgentRuntime run status, completed steps, and terminal outcome without mutating state.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: false,
    pinnedDiscovery: false,
)]
#[RequiresEntitlement(featureKey: 'ai.agents.enabled', appSlot: 'plan:base')]
#[RequiresPermission('agents.run.view')]
final readonly class GetAgentRunStatusQuery
{
    public const string LOGICAL_TOOL = 'agents.get_run_status';

    /**
     * @param Closure(string, string, string): ?array<string, mixed> $runReader
     *        `(string $accountId, string $companyId, string $runId): ?array`
     */
    public function __construct(
        private Closure $runReader,
    ) {}

    #[\NoDiscard]
    public function execute(GetAgentRunStatusInput $input, OperationContext $ctx): GetAgentRunStatusOutput
    {
        $runId = trim($input->runId, " \n\r\t\v");
        if ($runId === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'ai.invalid_run_id',
                detail: 'run_id must be a non-empty identifier.',
                httpStatusOverride: 422,
            );
        }

        $accountId = $ctx->accountId->value;
        $companyId = $ctx->activeCompanyId?->value ?? ($ctx->visibleCompanyIds[0] ?? null);
        if ($companyId === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'ai.company_scope_required',
                detail: 'Active company scope is required to read AgentRuntime run status (S11).',
                httpStatusOverride: 403,
            );
        }

        $record = ($this->runReader)($accountId, $companyId, $runId);
        if ($record === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'ai.agent_run_not_found',
                detail: sprintf('AgentRuntime run "%s" was not found in active company scope.', $runId),
                httpStatusOverride: 404,
            );
        }

        return new GetAgentRunStatusOutput(
            runId: (string) ($record['run_id'] ?? $runId),
            status: (string) ($record['status'] ?? 'accepted'),
            currentStep: is_int($record['current_step'] ?? null) ? $record['current_step'] : 0,
            maxSteps: is_int($record['max_steps'] ?? null) ? $record['max_steps'] : 12,
            killSwitched: (bool) ($record['kill_switched'] ?? false),
            terminalCode: is_string($record['terminal_code'] ?? null) ? $record['terminal_code'] : null,
            reverbChannel: is_string($record['reverb_channel'] ?? null) ? $record['reverb_channel'] : null,
        );
    }
}
