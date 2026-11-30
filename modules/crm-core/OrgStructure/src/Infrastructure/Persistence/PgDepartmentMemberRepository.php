<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure\Persistence;

use FlexCrm\Modules\OrgStructure\Application\Ports\DepartmentMemberRepositoryPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\DepartmentMemberRecord;

final readonly class PgDepartmentMemberRepository implements DepartmentMemberRepositoryPort
{
    public function __construct(
        private PgConnectionResolver $connections,
    ) {}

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
    ): array {
        $db = $this->connections->connection();
        $existing = $db->selectOne(
            <<<'SQL'
            SELECT id, role
              FROM org.org_department_members
             WHERE company_id = ? AND department_id = ? AND user_id = ?
            SQL,
            [$companyId, $departmentId, $userId],
            false,
        );

        if ($existing === null) {
            $db->insert(
                <<<'SQL'
                INSERT INTO org.org_department_members (id, company_id, department_id, user_id, role, is_primary)
                VALUES (?, ?, ?, ?, ?, ?)
                SQL,
                [$id, $companyId, $departmentId, $userId, $role, $isPrimary ? 'true' : 'false'],
            );

            return [
                'record' => new DepartmentMemberRecord($id, $companyId, $departmentId, $userId, $role, $isPrimary),
                'created' => true,
                'previousRole' => null,
            ];
        }

        $data = (array) $existing;
        $existingId = (string) $data['id'];
        $previousRole = (string) $data['role'];

        $db->update(
            <<<'SQL'
            UPDATE org.org_department_members
               SET role = ?, is_primary = ?
             WHERE company_id = ? AND department_id = ? AND user_id = ?
            SQL,
            [$role, $isPrimary ? 'true' : 'false', $companyId, $departmentId, $userId],
        );

        return [
            'record' => new DepartmentMemberRecord($existingId, $companyId, $departmentId, $userId, $role, $isPrimary),
            'created' => false,
            'previousRole' => $previousRole,
        ];
    }

    public function nextEventSequence(string $companyId, string $userId): int
    {
        $db = $this->connections->connection();
        $row = $db->selectOne(
            <<<'SQL'
            UPDATE org.org_company_members
               SET dept_member_event_seq = dept_member_event_seq + 1
             WHERE company_id = ? AND user_id = ?
            RETURNING dept_member_event_seq AS seq
            SQL,
            [$companyId, $userId],
            false,
        );
        if ($row !== null) {
            return (int) $row->seq;
        }

        $seqRow = $db->selectOne("SELECT pg_catalog.nextval('org.org_department_member_event_seq') AS seq", [], false);

        return (int) $seqRow->seq;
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
