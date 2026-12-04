<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ReconcileOrgSeatsInput
{
    public function __construct(
        public ?string $seatLimit = null,
    ) {}
}

final readonly class ReconcileOrgSeatsOutput
{
    public function __construct(
        public int $frozenCount,
        public int $unfrozenCount,
    ) {}
}

#[Operation(
    id: 'org.seats.reconcile',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    summary: 'Reconcile active organization seat allocations against the account quota limit.',
)]
#[ExposeMcp(
    name: 'org_reconcile_seats',
    description: 'Reconcile seat allocations and over-quota freezes under transaction advisory lock (requires confirmation).',
    idempotentHint: true,
)]
#[RequiresPermission('org.seats.manage')]
#[RequiresEntitlement(featureKey: 'ai.mcp_write.enabled', appSlot: 'plan:base')]
final readonly class ReconcileOrgSeatsAction
{
    public function __construct(
        private ?ReconcileSeatsAction $reconcile = null,
    ) {}

    #[\NoDiscard]
    public function execute(ReconcileOrgSeatsInput $in, OperationContext $ctx): ReconcileOrgSeatsOutput
    {
        if ($this->reconcile === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'org.reconcile_seats_unbound',
                detail: 'ReconcileSeatsAction is not bound in the current runtime context.',
            );
        }

        $actor = new OrgActorContext(
            accountId: $ctx->accountId->value,
            actorId: $ctx->actorUserId->value,
            activeCompanyId: $ctx->activeCompanyId?->value,
        );
        $result = $this->reconcile->execute($actor, $in->seatLimit);

        return new ReconcileOrgSeatsOutput(
            frozenCount: $result['frozen'],
            unfrozenCount: $result['unfrozen'],
        );
    }
}
