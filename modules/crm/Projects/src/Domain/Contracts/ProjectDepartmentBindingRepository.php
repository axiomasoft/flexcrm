<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Domain\Contracts;

use FlexCrm\Modules\Projects\Domain\Entities\ProjectDepartmentBinding;

interface ProjectDepartmentBindingRepository
{
    /**
     * @return list<ProjectDepartmentBinding>
     */
    #[\NoDiscard]
    public function listByProject(string $projectId): array;

    public function upsertBinding(ProjectDepartmentBinding $binding): ProjectDepartmentBinding;

    public function removeBinding(string $projectId, string $deptPath): bool;
}
