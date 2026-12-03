<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectMemberRepository;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectMember;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class PgProjectMemberRepository implements ProjectMemberRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    #[\NoDiscard]
    public function findMember(string $projectId, string $userId): ?ProjectMember
    {
        $row = $this->connection()->selectOne(
            'SELECT * FROM projects.project_members
             WHERE project_id = ?::uuid AND user_id = ?::uuid
             LIMIT 1',
            [$projectId, $userId],
        );

        return $row !== null ? $this->hydrate($row) : null;
    }

    #[\NoDiscard]
    public function listByProject(string $projectId): array
    {
        $rows = $this->connection()->select(
            'SELECT * FROM projects.project_members
             WHERE project_id = ?::uuid
             ORDER BY joined_at ASC, user_id ASC',
            [$projectId],
        );

        $members = [];
        foreach ($rows as $row) {
            $members[] = $this->hydrate($row);
        }

        return $members;
    }

    public function upsertMember(ProjectMember $member): ProjectMember
    {
        $row = $this->connection()->selectOne(
            'INSERT INTO projects.project_members (
                id, project_id, company_id, user_id, project_role, guest_scope, required_app_seat
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?
            ) ON CONFLICT (project_id, user_id) DO UPDATE
                SET project_role = EXCLUDED.project_role,
                    guest_scope = EXCLUDED.guest_scope,
                    required_app_seat = EXCLUDED.required_app_seat
            RETURNING *',
            [
                $member->id,
                $member->projectId,
                $member->companyId,
                $member->userId,
                $member->projectRole,
                $member->guestScope,
                $member->requiredAppSeat,
            ],
            false,
        );

        return $row !== null ? $this->hydrate($row) : $member;
    }

    public function removeMember(string $projectId, string $userId): bool
    {
        return $this->connection()->affectingStatement(
            'DELETE FROM projects.project_members
             WHERE project_id = ?::uuid AND user_id = ?::uuid',
            [$projectId, $userId],
        ) > 0;
    }

    private function hydrate(object|array $row): ProjectMember
    {
        $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);

        return new ProjectMember(
            id: (string) ($data['id'] ?? ''),
            projectId: (string) ($data['project_id'] ?? ''),
            companyId: (string) ($data['company_id'] ?? ''),
            userId: (string) ($data['user_id'] ?? ''),
            projectRole: (string) ($data['project_role'] ?? 'project_member'),
            guestScope: (string) ($data['guest_scope'] ?? 'assigned_or_followed_only'),
            requiredAppSeat: isset($data['required_app_seat']) && $data['required_app_seat'] !== '' ? (string) $data['required_app_seat'] : null,
            joinedAt: (string) ($data['joined_at'] ?? ''),
        );
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
