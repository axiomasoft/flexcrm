<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Contracts\Data;

final readonly class DepartmentMemberRecord
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $departmentId,
        public string $userId,
        public string $role,
        public bool $isPrimary,
    ) {}
}
