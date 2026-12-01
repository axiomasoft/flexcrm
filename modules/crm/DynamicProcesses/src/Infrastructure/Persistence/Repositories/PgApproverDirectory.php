<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\DynamicProcesses\Application\Approval\ApproverDirectory;
use Illuminate\Database\ConnectionInterface;

final class PgApproverDirectory implements ApproverDirectory
{
    public function candidates(ConnectionInterface $db, string $company, string $initiator, ?string $dept, array $spec): array
    {
        $department = $spec['department_id'] ?? $this->department($db, $company, $initiator, $dept, $spec['ambiguous_dept_policy'] ?? 'reject');
        $primary = match ($spec['type']) {
            'user' => [$spec['user_id']],
            'role' => array_column($db->select(<<<'SQL'
                SELECT DISTINCT a.principal_id AS user_id
                FROM access.acc_user_role_assignments a JOIN access.acc_roles r ON r.id = a.role_id
                WHERE a.company_id = ? AND a.principal_type = 'user' AND r.code = ?
                    AND (r.company_id IS NULL OR r.company_id = a.company_id)
                    AND r.deleted_at IS NULL AND NOT r.is_archived AND a.revoked_at IS NULL
                    AND (a.expires_at IS NULL OR a.expires_at > pg_catalog.clock_timestamp())
                    AND (a.department_id IS NULL OR a.department_id = CAST(? AS uuid))
                ORDER BY user_id LIMIT 100
                SQL, [$company, $spec['role'], $department], false), 'user_id'),
            default => [],
        };
        if ($department === null) {
            return $primary;
        }
        $heads = $db->select(<<<'SQL'
            SELECT head.head_user_id AS user_id
            FROM org.org_departments leaf JOIN org.org_departments head
                ON head.company_id = leaf.company_id AND head.path OPERATOR(ext.@>) leaf.path
            WHERE leaf.company_id = ? AND leaf.id = ? AND leaf.deleted_at IS NULL
                AND head.deleted_at IS NULL AND head.head_user_id IS NOT NULL
            ORDER BY ext.nlevel(head.path) DESC LIMIT 100
            SQL, [$company, $department], false);

        return array_values(array_unique([...$primary, ...array_column($heads, 'user_id')]));
    }

    public function department(ConnectionInterface $db, string $company, string $user, ?string $explicit = null, string $policy = 'reject'): ?string
    {
        $rows = $db->select(<<<'SQL'
            SELECT m.department_id, m.is_primary
            FROM org.org_department_members m JOIN org.org_departments d ON d.id = m.department_id
              AND d.company_id = m.company_id AND d.deleted_at IS NULL
            WHERE m.company_id = ? AND m.user_id = ?
            ORDER BY (m.department_id = CAST(? AS uuid)) DESC NULLS LAST, m.is_primary DESC, m.department_id
            LIMIT 2
            SQL, [$company, $user, $explicit], false);
        if ($rows === []) {
            return null;
        }
        $first = $rows[0];

        return count($rows) === 1 || $first->department_id === $explicit || $first->is_primary === true || $policy === 'first'
            ? $first->department_id : null;
    }

    public function isActive(ConnectionInterface $db, string $company, string $user): bool
    {
        return $db->selectOne(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM org.org_company_members m JOIN org.org_users u ON u.id = m.user_id
                WHERE m.company_id = ? AND m.user_id = ? AND m.deleted_at IS NULL
                    AND u.deleted_at IS NULL AND u.status = 'active' AND u.seat_state = 'active'
            ) AS ok
            SQL, [$company, $user], false)?->ok === true;
    }

    public function roleExists(ConnectionInterface $db, string $company, string $role): bool
    {
        return $db->selectOne(<<<'SQL'
            SELECT EXISTS (SELECT 1 FROM access.acc_roles WHERE (company_id = ? OR company_id IS NULL)
                AND code = ? AND deleted_at IS NULL AND NOT is_archived) AS ok
            SQL, [$company, $role], false)?->ok === true;
    }
}
