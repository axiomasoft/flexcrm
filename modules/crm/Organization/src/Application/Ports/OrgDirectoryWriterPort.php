<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

interface OrgDirectoryWriterPort
{
    /** @param array<string, mixed> $changes */
    public function updateCompany(string $id, array $changes): void;

    /** @param array<string, mixed> $changes */
    public function updateDepartment(string $id, string $companyId, array $changes): void;

    public function changeCompanyMembership(string $companyId, string $userId, bool $add): void;

    public function lockDepartmentMember(string $companyId, string $departmentId, string $userId): ?object;

    public function hasCompanyMember(string $company, string $id): bool;
}
