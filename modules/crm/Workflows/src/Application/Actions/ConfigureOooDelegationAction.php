<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Domain\Contracts\OooDelegationRepository;
use FlexCrm\Modules\Workflows\Domain\Entities\OooDelegation;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ConfigureOooDelegationInput
{
    public function __construct(
        public string $delegatorUserId,
        public string $delegateUserId,
        public string $startsAtIso,
        public string $endsAtIso,
        public ?string $reason = null,
    ) {}
}

final readonly class ConfigureOooDelegationOutput
{
    public function __construct(
        public string $delegationId,
        public string $delegatorUserId,
        public string $delegateUserId,
        public string $startsAtIso,
        public string $endsAtIso,
        public bool $isActive,
    ) {}
}

#[Operation(
    id: 'workflows.approvals.configure_ooo',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Configure an Out-of-Office approval delegation window (HITL ConfirmationGate).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/workflows/ooo-delegations', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/workflows/approvals/configure-ooo', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'workflows_configure_ooo_delegation',
    description: 'Configure an out-of-office approval delegation from one user to a deputy.',
    idempotentHint: false,
)]
#[RequiresPermission(permissionKey: 'workflows.approval.delegate')]
#[RequiresEntitlement(featureKey: 'workflows.core.enabled', appSlot: 'plan:base')]
final readonly class ConfigureOooDelegationAction
{
    public function __construct(
        private OooDelegationRepository $delegations,
    ) {}

    #[\NoDiscard]
    public function execute(ConfigureOooDelegationInput $input, OperationContext $ctx): ConfigureOooDelegationOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'workflows.active_company_required',
            detail: 'Active company context is required.',
        );

        if ($input->delegatorUserId === $input->delegateUserId) {
            throw WorkflowsProblems::fromCode('ooo_self_delegation', 422, 'Delegator and delegate must be different users.');
        }

        $startsAt = new DateTimeImmutable($input->startsAtIso);
        $endsAt = new DateTimeImmutable($input->endsAtIso);
        if ($endsAt <= $startsAt) {
            throw WorkflowsProblems::fromCode('ooo_invalid_window', 422, 'OOO delegation endsAt must be after startsAt.');
        }

        $delegation = new OooDelegation(
            id: UuidV7::generate(),
            companyId: $companyId,
            delegatorUserId: $input->delegatorUserId,
            delegateUserId: $input->delegateUserId,
            startsAt: $startsAt,
            endsAt: $endsAt,
            isActive: true,
            reason: $input->reason,
        );

        $saved = $this->delegations->save($delegation);

        return new ConfigureOooDelegationOutput(
            delegationId: $saved->id,
            delegatorUserId: $saved->delegatorUserId,
            delegateUserId: $saved->delegateUserId,
            startsAtIso: $saved->startsAt->format(DateTimeImmutable::ATOM),
            endsAtIso: $saved->endsAt->format(DateTimeImmutable::ATOM),
            isActive: $saved->isActive,
        );
    }
}
