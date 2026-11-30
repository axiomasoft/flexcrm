<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Ports;

interface RoleAssignmentRepositoryPort
{
    /** @return array{data: list<object>, next_cursor: ?string} */
    public function paginateAssignments(object $db, string $companyId, int $limit, ?string $after): array;

    public function findAssignment(object $db, string $companyId, string $assignmentId, bool $lock): object;

    public function tryLockUserAccess(object $db, string $userId): bool;

    public function assertActiveMemberAndDepartment(object $db, string $companyId, string $userId, ?string $departmentId): void;

    public function insertAssignment(
        object $db,
        string $id,
        string $companyId,
        string $principalType,
        string $principalId,
        string $roleId,
        ?string $departmentId,
        string $grantedByPrincipalId,
        bool $isDefault,
    ): int;

    public function revokeAssignment(
        object $db,
        string $assignmentId,
        string $companyId,
        string $principalType,
        string $principalId,
    ): int;
}
