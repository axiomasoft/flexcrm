<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Domain\ValueObjects\ProjectPrincipalUrn;

final readonly class ProjectDepartmentBinding
{
    private const string LTREE_PATTERN = '/\A[A-Za-z0-9_]{1,256}(\.[A-Za-z0-9_]{1,256})*\z/';

    public function __construct(
        public string $id,
        public string $projectId,
        public string $companyId,
        public string $deptPath,
        public bool $includeSubdepartments = true,
        public string $defaultProjectRole = 'project_member',
        public string $createdAt = '',
    ) {
        if (preg_match(self::LTREE_PATTERN, $deptPath) !== 1) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_dept_path',
                'Department binding requires a valid ltree path.',
            );
        }

        if (! in_array($defaultProjectRole, ProjectMember::ALLOWED_ROLES, true)) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_project_role',
                sprintf('Unsupported default project role "%s".', $defaultProjectRole),
            );
        }
    }

    #[\NoDiscard]
    public function departmentUrn(): ProjectPrincipalUrn
    {
        return ProjectPrincipalUrn::forDepartment($this->deptPath);
    }

    #[\NoDiscard]
    public function matchesActorDepartment(?string $actorDeptLtree): bool
    {
        if ($actorDeptLtree === null || $actorDeptLtree === '') {
            return false;
        }

        if ($actorDeptLtree === $this->deptPath) {
            return true;
        }

        return $this->includeSubdepartments && str_starts_with($actorDeptLtree, $this->deptPath.'.');
    }
}
