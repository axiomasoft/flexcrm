<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Domain\Contracts;

interface DepartmentHierarchyReader
{
    public function getDeptPath(string $companyId, string $departmentId): ?string;
}
