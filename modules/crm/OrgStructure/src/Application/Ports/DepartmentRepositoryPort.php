<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Ports;

use FlexCrm\Modules\OrgStructure\Contracts\Data\DepartmentNode;

interface DepartmentRepositoryPort
{
    public function findById(string $companyId, string $departmentId): ?DepartmentNode;

    /**
     * @return list<DepartmentNode>
     */
    public function findSubtree(string $companyId, string $rootPath): array;

    public function insert(DepartmentNode $department): void;

    /**
     * @param  array<string, string>  $pathRewrites  Map of department_id => new ltree path
     */
    public function updatePaths(string $companyId, string $movedDepartmentId, ?string $newParentId, array $pathRewrites): int;

    public function softDelete(string $companyId, string $departmentId): bool;

    public function currentOrgEpoch(): int;
}
