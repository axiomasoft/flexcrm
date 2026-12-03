<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Repositories;

use FlexCrm\Modules\Organization\Application\Ports\DepartmentMemberRepositoryPort;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentMemberRecord;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;

readonly class PgDepartmentMemberRepository implements DepartmentMemberRepositoryPort
{
    public function __construct(
        private PgConnectionResolver $connections,
    ) {}

    /**
     * Atomically upserts a department membership row while locking existing rows to
     * capture previous role state without TOCTOU race crashes on concurrent inserts.
     *
     * @return array{record: DepartmentMemberRecord, created: bool, previousRole: ?string}
     */
    public function upsertMember(
        string $id,
        string $companyId,
        string $departmentId,
        string $userId,
        string $role,
        bool $isPrimary,
    ): array {
        $db = $this->connections->connection();
        $existing = $db->selectOne(
            <<<'SQL'
            SELECT id, role
              FROM org.org_department_members
             WHERE company_id = ?::uuid AND department_id = ?::uuid AND user_id = ?::uuid
               FOR UPDATE
            SQL,
            [$companyId, $departmentId, $userId],
            false,
        );
        $previousRole = $existing !== null ? (string) ((array) $existing)['role'] : null;

        $row = $db->selectOne(
            <<<'SQL'
            INSERT INTO org.org_department_members (id, company_id, department_id, user_id, role, is_primary)
            VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?)
            ON CONFLICT (company_id, department_id, user_id)
            DO UPDATE SET
                role = EXCLUDED.role,
                is_primary = EXCLUDED.is_primary
            RETURNING id, (xmax = 0) AS created
            SQL,
            [$id, $companyId, $departmentId, $userId, $role, $isPrimary ? 'true' : 'false'],
            false,
        );

        $data = (array) $row;
        $recordId = (string) $data['id'];
        $created = in_array($data['created'], [true, 1, '1', 't'], true);

        return [
            'record' => new DepartmentMemberRecord($recordId, $companyId, $departmentId, $userId, $role, $isPrimary),
            'created' => $created,
            'previousRole' => $created ? null : $previousRole,
        ];
    }

    public function nextEventSequence(string $companyId, string $userId): int
    {
        $row = $this->connections->connection()->selectOne(
            <<<'SQL'
            INSERT INTO org.org_department_member_event_sequences (company_id, user_id, last_seq)
            VALUES (?::uuid, ?::uuid, 1)
            ON CONFLICT (company_id, user_id)
            DO UPDATE SET last_seq = org.org_department_member_event_sequences.last_seq + 1
            RETURNING last_seq AS seq
            SQL,
            [$companyId, $userId],
            false,
        );

        return (int) ((array) $row)['seq'];
    }

    public function deleteMember(string $companyId, string $departmentId, string $userId): bool
    {
        return $this->connections->connection()->delete(
            <<<'SQL'
            DELETE FROM org.org_department_members
             WHERE company_id = ? AND department_id = ? AND user_id = ?
            SQL,
            [$companyId, $departmentId, $userId],
        ) > 0;
    }
}
