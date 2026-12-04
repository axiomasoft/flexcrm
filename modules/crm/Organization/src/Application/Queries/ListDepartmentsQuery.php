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

final readonly class ListDepartmentsInput
{
    public function __construct(
        public ?string $parentDepartmentId = null,
        public int $limit = 50,
    ) {}
}

final readonly class DepartmentListItem
{
    public function __construct(
        public string $departmentId,
        public ?string $parentId,
        public string $name,
        public ?string $code,
        public string $path,
    ) {}
}

final readonly class ListDepartmentsOutput
{
    /**
     * @param list<DepartmentListItem> $departments
     */
    public function __construct(
        public array $departments,
        public int $totalCount,
    ) {}
}

#[Operation(
    id: 'org.departments.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    summary: 'List visible departments within the active company and optional parent department.',
)]
#[ExposeMcp(
    name: 'org_list_departments',
    description: 'List departments in the active company subtree (bounded 1..100).',
    readOnlyHint: true,
)]
#[RequiresPermission('org.department.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class ListDepartmentsQuery
{
    public function __construct(
        private ?DepartmentRepository $departments = null,
    ) {}

    #[\NoDiscard]
    public function execute(ListDepartmentsInput $in, OperationContext $ctx): ListDepartmentsOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'org.active_company_required',
            detail: 'Listing departments requires an active company context.',
        );

        if ($this->departments === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'org.department_repository_unbound',
                detail: 'DepartmentRepository is not bound in the current runtime context.',
            );
        }

        $rootPath = $ctx->orgScopeLtree ?? 'root';
        if ($in->parentDepartmentId !== null && $in->parentDepartmentId !== '') {
            $parent = $this->departments->findById($companyId, $in->parentDepartmentId);
            if ($parent === null) {
                throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'org.department_not_found',
                    detail: 'Parent department was not found in the active company.',
                );
            }
            $rootPath = $parent->path;
        }

        $limit = max(1, min(100, $in->limit));
        $rows = array_slice($this->departments->findSubtree($companyId, $rootPath), 0, $limit);
        $items = [];
        foreach ($rows as $row) {
            $items[] = new DepartmentListItem(
                departmentId: $row->id,
                parentId: $row->parentId,
                name: $row->name,
                code: $row->code,
                path: $row->path,
            );
        }

        return new ListDepartmentsOutput(
            departments: $items,
            totalCount: count($items),
        );
    }
}
