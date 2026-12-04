<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetOrgTreeInput
{
    public function __construct(
        public ?string $rootPath = null,
    ) {}
}

final readonly class OrgTreeNodeItem
{
    public function __construct(
        public string $departmentId,
        public ?string $parentId,
        public string $name,
        public string $path,
        public int $sortOrder,
    ) {}
}

final readonly class GetOrgTreeOutput
{
    /**
     * @param list<OrgTreeNodeItem> $nodes
     */
    public function __construct(
        public array $nodes,
        public int $orgEpoch,
    ) {}
}

#[Operation(
    id: 'org.tree.get',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    summary: 'Return department hierarchy subtree for the active company.',
)]
#[ExposeMcp(
    name: 'org_get_tree',
    description: 'Read the company department ltree hierarchy subtree from an optional root path.',
    readOnlyHint: true,
)]
#[RequiresPermission('org.tree.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class GetOrgTreeQuery
{
    public function __construct(
        private ?DepartmentRepository $departments = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetOrgTreeInput $in, OperationContext $ctx): GetOrgTreeOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'org.active_company_required',
            detail: 'Reading the organization tree requires an active company context.',
        );

        if ($this->departments === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'org.department_repository_unbound',
                detail: 'DepartmentRepository is not bound in the current runtime context.',
            );
        }

        $rootPath = $in->rootPath !== null && $in->rootPath !== '' ? $in->rootPath : ($ctx->orgScopeLtree ?? 'root');
        $rows = $this->departments->findSubtree($companyId, $rootPath);
        $nodes = [];
        foreach ($rows as $row) {
            $nodes[] = new OrgTreeNodeItem(
                departmentId: $row->id,
                parentId: $row->parentId,
                name: $row->name,
                path: $row->path,
                sortOrder: $row->sortOrder,
            );
        }

        return new GetOrgTreeOutput(
            nodes: $nodes,
            orgEpoch: $this->departments->currentOrgEpoch(),
        );
    }
}
