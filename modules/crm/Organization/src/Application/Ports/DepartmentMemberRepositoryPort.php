<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

use FlexCrm\Modules\Organization\Contracts\Data\DepartmentMemberRecord;

interface DepartmentMemberRepositoryPort
{
    /**
     * @return array{record: DepartmentMemberRecord, created: bool, previousRole: ?string}
     */
    public function upsertMember(
        string $id,
        string $companyId,
        string $departmentId,
        string $userId,
        string $role,
        bool $isPrimary,
    ): array;

    public function nextEventSequence(string $companyId, string $userId): int;

    public function deleteMember(string $companyId, string $departmentId, string $userId): bool;
}
