<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Repositories;

use FlexCrm\Modules\Organization\Application\Ports\DepartmentMemberRepository;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentMemberRecord;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;

readonly class PgDepartmentMemberRepository implements DepartmentMemberRepository
{
    public function __construct(
        private PgConnectionResolver $connections,
    ) {}

    /** @return array{record: DepartmentMemberRecord, created: bool, previousRole: ?string, previousPrimary: ?bool}|null */
    public function upsertMember(
        string $id,
        string $companyId,
        string $departmentId,
        string $userId,
        string $role,
        bool $isPrimary,
        bool $addOnly = false,
    ): ?array {
        $db = $this->connections->connection();
        $conflict = $addOnly ? 'DO NOTHING' : 'DO UPDATE SET role = EXCLUDED.role, is_primary = EXCLUDED.is_primary';
        $row = $db->selectOne(<<<SQL
            INSERT INTO org.org_department_members (id, company_id, department_id, user_id, role, is_primary)
            VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?)
            ON CONFLICT (company_id, department_id, user_id) $conflict
            RETURNING id, OLD.role AS previous_role, OLD.is_primary AS previous_primary
            SQL,
            [$id, $companyId, $departmentId, $userId, $role, $isPrimary ? 'true' : 'false'],
            false,
        );
        if ($row === null) {
            return null;
        }

        return [
            'record' => new DepartmentMemberRecord($row->id, $companyId, $departmentId, $userId, $role, $isPrimary),
            'created' => $row->previous_role === null,
            'previousRole' => $row->previous_role,
            'previousPrimary' => $row->previous_primary === null ? null : in_array($row->previous_primary, [true, 1, '1', 't'], true),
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
