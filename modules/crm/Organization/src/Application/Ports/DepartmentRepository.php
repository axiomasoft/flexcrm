<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

use FlexCrm\Modules\Organization\Contracts\Data\DepartmentNode;

interface DepartmentRepository
{
    public function findById(string $companyId, string $departmentId): ?DepartmentNode;

    /**
     * Depth-then-id order, including the root. Null reads the whole subtree; a positive limit stops after that many nodes.
     *
     * @return list<DepartmentNode>
     */
    public function findSubtree(string $companyId, string $rootPath, ?int $limit = null): array;

    public function insert(DepartmentNode $department): void;

    /**
     * @param  array<string, string>  $pathRewrites  Map of department_id => new ltree path
     */
    public function updatePaths(string $companyId, string $movedDepartmentId, ?string $newParentId, array $pathRewrites): int;

    public function softDelete(string $companyId, string $departmentId): bool;

    public function currentOrgEpoch(): int;
}
