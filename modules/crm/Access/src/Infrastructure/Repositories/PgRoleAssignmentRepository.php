<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexCrm\Modules\Access\Application\Ports\RoleAssignmentRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

final readonly class PgRoleAssignmentRepository implements RoleAssignmentRepository
{
    private const string TABLE = 'access.acc_user_role_assignments';

    public function paginateAssignments(object $db, string $companyId, int $limit, ?string $after): array
    {
        assert($db instanceof ConnectionInterface);
        $rows = $db->table(self::TABLE)
            ->where('company_id', $companyId)
            ->whereNull('revoked_at')
            ->when($after !== null, static fn (Builder $q) => $q->where('id', '>', $after))
            ->orderBy('id')
            ->limit($limit + 1)
            ->get()
            ->all();
        $page = array_slice($rows, 0, $limit);

        return [
            'data' => $page,
            'next_cursor' => count($rows) > $limit ? $page[$limit - 1]->id : null,
        ];
    }

    public function findAssignment(object $db, string $companyId, string $assignmentId, bool $lock): object
    {
        assert($db instanceof ConnectionInterface);
        $query = $db->table(self::TABLE)->where('id', $assignmentId)->where('company_id', $companyId);
        if ($lock) {
            $query->lock('FOR UPDATE NOWAIT');
        }

        return $query->first() ?? throw AccessControlProblems::fromCode('resource_not_found', 404);
    }

    public function tryLockUserAccess(object $db, string $userId): bool
    {
        assert($db instanceof ConnectionInterface);

        return $db->scalar(
            'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
            ['access:user:'.$userId],
            false,
        ) === true;
    }

    public function assertActiveMemberAndDepartment(object $db, string $companyId, string $userId, ?string $departmentId): void
    {
        assert($db instanceof ConnectionInterface);
        $member = $db->table('org.org_company_members as m')
            ->join('org.org_users as u', 'u.id', '=', 'm.user_id')
            ->where('m.company_id', $companyId)
            ->where('m.user_id', $userId)
            ->whereNull('m.deleted_at')
            ->whereNull('u.deleted_at')
            ->where('u.status', 'active')
            ->lock('FOR SHARE OF m NOWAIT')
            ->first(['u.id']);
        if ($member === null) {
            throw AccessControlProblems::fromCode('membership_revoked', 403);
        }
        if ($departmentId !== null && !$db->table('org.org_departments')
            ->where('id', $departmentId)
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->exists()) {
            throw AccessControlProblems::fromCode('resource_not_found', 404);
        }
    }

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
    ): int {
        assert($db instanceof ConnectionInterface);
        $db->table(self::TABLE)->insert([
            'id' => $id,
            'company_id' => $companyId,
            'principal_type' => $principalType,
            'principal_id' => $principalId,
            'role_id' => $roleId,
            'department_id' => $departmentId,
            'granted_by_principal_id' => $grantedByPrincipalId,
            'is_default' => $isDefault,
        ]);

        return $this->readAccessEpoch($db, $companyId, $principalType, $principalId);
    }

    public function revokeAssignment(
        object $db,
        string $assignmentId,
        string $companyId,
        string $principalType,
        string $principalId,
    ): int {
        assert($db instanceof ConnectionInterface);
        $now = $db->raw('pg_catalog.clock_timestamp()');
        $db->table(self::TABLE)
            ->where('id', $assignmentId)
            ->whereNull('revoked_at')
            ->update(['is_default' => false, 'revoked_at' => $now, 'updated_at' => $now]);

        return $this->readAccessEpoch($db, $companyId, $principalType, $principalId);
    }

    private function readAccessEpoch(ConnectionInterface $db, string $companyId, string $principalType, string $principalId): int
    {
        return (int) $db->table('access.acc_epoch_fence')
            ->where('company_id', $companyId)
            ->where('principal_type', $principalType)
            ->where('principal_id', $principalId)
            ->value('access_epoch');
    }
}
