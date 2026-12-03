<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts;

use FlexCrm\Modules\Organization\Contracts\Data\DepartmentMemberRecord;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentNode;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Contracts\Data\TreeMoveResult;

interface DepartmentTreeServiceInterface
{
    public function createDepartment(
        OrgActorContext $context,
        string $companyId,
        string $name,
        ?string $parentId = null,
        ?string $code = null,
        ?string $headUserId = null,
        int $sortOrder = 0,
        ?string $departmentId = null,
    ): DepartmentNode;

    public function moveSubtree(
        OrgActorContext $context,
        string $companyId,
        string $departmentId,
        ?string $newParentId,
    ): TreeMoveResult;

    public function archiveDepartment(
        OrgActorContext $context,
        string $companyId,
        string $departmentId,
    ): int;

    public function assignMember(
        OrgActorContext $context,
        string $companyId,
        string $departmentId,
        string $userId,
        string $role = 'member',
        bool $isPrimary = false,
    ): DepartmentMemberRecord;

    public function removeMember(
        OrgActorContext $context,
        string $companyId,
        string $departmentId,
        string $userId,
    ): void;
}
