<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Organization\Application\DepartmentTreeService;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class AssignMemberInput
{
    public function __construct(
        public string $departmentId,
        public string $userUuid,
        public string $departmentRole = 'member',
        public bool $isPrimary = false,
    ) {}
}

final readonly class AssignMemberOutput
{
    public function __construct(
        public string $departmentId,
        public string $userUuid,
        public string $departmentRole,
        public bool $isPrimary,
    ) {}
}

#[Operation(
    id: 'org.members.assign',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    summary: 'Assign a member to a department in the active company.',
)]
#[ExposeMcp(
    name: 'org_assign_member',
    description: 'Assign a user to an organization department with primary flag and department role (requires confirmation).',
    idempotentHint: true,
)]
#[RequiresPermission('org.member.assign')]
#[RequiresEntitlement(featureKey: 'ai.mcp_write.enabled', appSlot: 'plan:base')]
final readonly class AssignMemberAction
{
    public function __construct(
        private ?DepartmentTreeService $tree = null,
    ) {}

    #[\NoDiscard]
    public function execute(AssignMemberInput $in, OperationContext $ctx): AssignMemberOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'org.active_company_required',
            detail: 'Assigning a member requires an active company context.',
        );

        if ($this->tree === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'org.department_tree_unbound',
                detail: 'DepartmentTreeService is not bound in the current runtime context.',
            );
        }

        $actor = new OrgActorContext(
            accountId: $ctx->accountId->value,
            actorId: $ctx->actorUserId->value,
            activeCompanyId: $companyId,
        );
        $record = $this->tree->assignMember(
            context: $actor,
            companyId: $companyId,
            departmentId: $in->departmentId,
            userId: $in->userUuid,
            role: $in->departmentRole,
            isPrimary: $in->isPrimary,
        );

        return new AssignMemberOutput(
            departmentId: $record->departmentId,
            userUuid: $record->userId,
            departmentRole: $record->role,
            isPrimary: $record->isPrimary,
        );
    }
}
