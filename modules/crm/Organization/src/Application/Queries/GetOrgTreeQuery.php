<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Queries;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentRepository;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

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
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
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

        $rootPath = $in->rootPath !== null && $in->rootPath !== '' ? $in->rootPath : ($ctx->scopePath ?? 'root');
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
