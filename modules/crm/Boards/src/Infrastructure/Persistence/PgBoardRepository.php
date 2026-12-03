<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Infrastructure\Persistence;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardRepository;
use FlexCrm\Modules\Boards\Domain\Entities\Board;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class PgBoardRepository implements BoardRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    public function save(Board $board, ?int $expectedVersion = null): Board
    {
        $conn = $this->connection();
        if ($expectedVersion === null) {
            $row = $conn->selectOne(
                'INSERT INTO boards.boards (
                    id, company_id, project_id, saved_view_id, owner_user_id,
                    sprint_id, title, column_mode, entity_type, sub_group_by_field, version
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid,
                    ?::uuid, ?, ?, ?, ?, ?
                ) RETURNING *',
                [
                    $board->id,
                    $board->companyId,
                    $board->projectId,
                    $board->savedViewId,
                    $board->ownerUserId,
                    $board->sprintId,
                    $board->title,
                    $board->columnMode,
                    $board->entityType,
                    $board->subGroupByField,
                    $board->version,
                ],
                false,
            );

            return $row !== null ? $this->hydrate($row) : $board;
        }

        $row = $conn->selectOne(
            'UPDATE boards.boards
             SET title = ?,
                 sprint_id = ?::uuid,
                 sub_group_by_field = ?,
                 version = ?,
                 updated_at = pg_catalog.clock_timestamp()
             WHERE id = ?::uuid
               AND version = ?
             RETURNING *',
            [
                $board->title,
                $board->sprintId,
                $board->subGroupByField,
                $board->version,
                $board->id,
                $expectedVersion,
            ],
            false,
        );

        if ($row === null) {
            throw new DomainProblem(
                ProblemCategory::Conflict,
                'boards.version_conflict',
                'Board optimistic concurrency version mismatch.',
                context: ['board_id' => $board->id, 'expected_version' => $expectedVersion],
            );
        }

        return $this->hydrate($row);
    }

    #[\NoDiscard]
    public function findById(string $boardId): ?Board
    {
        $row = $this->connection()->selectOne(
            'SELECT * FROM boards.boards WHERE id = ?::uuid LIMIT 1',
            [$boardId],
        );

        return $row !== null ? $this->hydrate($row) : null;
    }

    #[\NoDiscard]
    public function listVisible(?string $projectId = null, ?string $entityType = null, ?string $columnMode = null, int $limit = 50): array
    {
        $clamped = max(1, min(50, $limit));
        $rows = $this->connection()->select(
            'SELECT * FROM boards.boards
             WHERE (?::uuid IS NULL OR project_id = ?::uuid)
               AND (?::text IS NULL OR entity_type = ?::text)
               AND (?::text IS NULL OR column_mode = ?::text)
             ORDER BY id ASC
             LIMIT ?',
            [$projectId, $projectId, $entityType, $entityType, $columnMode, $columnMode, $clamped],
        );

        $boards = [];
        foreach ($rows as $row) {
            $boards[] = $this->hydrate($row);
        }

        return $boards;
    }

    private function hydrate(object|array $row): Board
    {
        $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);

        return new Board(
            id: (string) ($data['id'] ?? ''),
            companyId: (string) ($data['company_id'] ?? ''),
            title: (string) ($data['title'] ?? ''),
            columnMode: (string) ($data['column_mode'] ?? 'board_custom'),
            entityType: (string) ($data['entity_type'] ?? ''),
            projectId: isset($data['project_id']) && $data['project_id'] !== '' ? (string) $data['project_id'] : null,
            savedViewId: isset($data['saved_view_id']) && $data['saved_view_id'] !== '' ? (string) $data['saved_view_id'] : null,
            ownerUserId: isset($data['owner_user_id']) && $data['owner_user_id'] !== '' ? (string) $data['owner_user_id'] : null,
            sprintId: isset($data['sprint_id']) && $data['sprint_id'] !== '' ? (string) $data['sprint_id'] : null,
            subGroupByField: isset($data['sub_group_by_field']) && $data['sub_group_by_field'] !== '' ? (string) $data['sub_group_by_field'] : null,
            version: (int) ($data['version'] ?? 1),
            createdAt: (string) ($data['created_at'] ?? ''),
            updatedAt: (string) ($data['updated_at'] ?? ''),
        );
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
