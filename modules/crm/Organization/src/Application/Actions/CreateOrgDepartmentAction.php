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

final readonly class CreateOrgDepartmentInput
{
    public function __construct(
        public string $name,
        public ?string $parentId = null,
        public ?string $code = null,
        public ?string $headUserUuid = null,
        public int $sortOrder = 0,
    ) {}
}

final readonly class CreateOrgDepartmentOutput
{
    public function __construct(
        public string $departmentId,
        public string $name,
        public string $path,
    ) {}
}

#[Operation(
    id: 'org.departments.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    summary: 'Create a department node in the active company ltree hierarchy.',
)]
#[ExposeMcp(
    name: 'org_create_department',
    description: 'Create a new department under the active company or optional parent department.',
    idempotentHint: false,
)]
#[RequiresPermission('org.department.create')]
#[RequiresEntitlement(featureKey: 'ai.mcp_write.enabled', appSlot: 'plan:base')]
final readonly class CreateOrgDepartmentAction
{
    public function __construct(
        private ?DepartmentTreeService $tree = null,
    ) {}

    #[\NoDiscard]
    public function execute(CreateOrgDepartmentInput $in, OperationContext $ctx): CreateOrgDepartmentOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'org.active_company_required',
            detail: 'Creating a department requires an active company context.',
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
        $node = $this->tree->createDepartment(
            context: $actor,
            companyId: $companyId,
            name: $in->name,
            parentId: $in->parentId,
            code: $in->code,
            headUserId: $in->headUserUuid,
            sortOrder: $in->sortOrder,
        );

        return new CreateOrgDepartmentOutput(
            departmentId: $node->id,
            name: $node->name,
            path: $node->path,
        );
    }
}
