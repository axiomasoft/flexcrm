<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Pg;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\Task;
use FlexCrm\Modules\Tasks\Domain\Enums\TaskStatus;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\DurationSeconds;
use Illuminate\Database\ConnectionInterface;
use JsonException;
use stdClass;

/**
 * PostgreSQL 19 repository for `tasks.tsk_tasks`, `boards.board_card_positions` read projections,
 * and idempotent `ON CONFLICT DO SELECT` event spawning (`tasks.tsk_spawn_receipts`).
 */
final readonly class PgTaskRepository implements TaskRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    public function findById(string $companyId, string $taskId, bool $forUpdate = false): ?Task
    {
        $sql = 'SELECT * FROM tasks.tsk_tasks
                WHERE company_id = ?::uuid AND id = ?::uuid AND deleted_at IS NULL';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->connection()->selectOne($sql, [$companyId, $taskId], useReadPdo: ! $forUpdate);

        return $row !== null ? $this->hydrate($row) : null;
    }

    public function search(string $companyId, array $filters, int $limit = 50, ?string $afterId = null): array
    {
        $clampedLimit = max(1, min(50, $limit));
        $queryText = isset($filters['query']) && is_string($filters['query']) && trim($filters['query']) !== ''
            ? '%'.self::escapeLike(trim($filters['query'])).'%'
            : null;
        $projectId = isset($filters['project_id']) && is_string($filters['project_id']) ? strtolower(trim($filters['project_id'])) : null;
        $status = isset($filters['status']) && is_string($filters['status']) ? strtolower(trim($filters['status'])) : null;
        $assigneeId = isset($filters['assignee_user_id']) && is_string($filters['assignee_user_id']) ? strtolower(trim($filters['assignee_user_id'])) : null;

        $rows = $this->connection()->select(
            "SELECT * FROM tasks.tsk_tasks
             WHERE company_id = ?::uuid
               AND deleted_at IS NULL
               AND (?::text IS NULL OR title ILIKE ? ESCAPE '\\')
               AND (?::uuid IS NULL OR project_id = ?::uuid)
               AND (?::text IS NULL OR status = ?::text)
               AND (?::uuid IS NULL OR assignee_id = ?::uuid)
               AND (?::uuid IS NULL OR id > ?::uuid)
             ORDER BY id ASC
             LIMIT ?",
            [
                $companyId,
                $queryText,
                $queryText,
                $projectId,
                $projectId,
                $status,
                $status,
                $assigneeId,
                $assigneeId,
                $afterId,
                $afterId,
                $clampedLimit,
            ],
        );

        $tasks = [];
        foreach ($rows as $row) {
            $tasks[] = $this->hydrate($row);
        }

        return $tasks;
    }

    public function create(Task $task): Task
    {
        $customJson = json_encode(
            $task->customFields === [] ? (object) [] : $task->customFields,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $row = $this->connection()->selectOne(
            'INSERT INTO tasks.tsk_tasks (
                id, company_id, project_id, stage_id, sprint_id, parent_task_id, task_type_id,
                title, description, status, priority, requires_acceptance,
                author_id, assignee_id, planned_start_at, due_at,
                estimated_seconds, logged_seconds, custom_data, version
             ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid,
                ?, ?, ?, ?, ?,
                ?::uuid, ?::uuid, ?::timestamptz, ?::timestamptz,
                ?, ?, ?::jsonb, ?
             ) RETURNING *',
            [
                $task->id,
                $task->companyId,
                $task->projectId,
                $task->stageId,
                $task->sprintId,
                $task->parentTaskId,
                $task->taskTypeId,
                $task->title,
                $task->description,
                $task->status->value,
                $task->priority,
                $task->requiresAcceptance,
                $task->creatorUserId,
                $task->assigneeUserId ?? $task->creatorUserId,
                $task->plannedStartAt?->format(DateTimeImmutable::ATOM),
                $task->dueAt?->format(DateTimeImmutable::ATOM),
                $task->estimatedSeconds->seconds,
                $task->loggedSeconds->seconds,
                $customJson,
                $task->version,
            ],
            false,
        );

        return $row !== null ? $this->hydrate($row) : $task;
    }

    public function updateWithOcc(Task $task, int $expectedVersion): Task
    {
        $customJson = json_encode(
            $task->customFields === [] ? (object) [] : $task->customFields,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $row = $this->connection()->selectOne(
            'UPDATE tasks.tsk_tasks
             SET title = ?,
                 description = ?,
                 priority = ?,
                 project_id = ?::uuid,
                 sprint_id = ?::uuid,
                 stage_id = ?::uuid,
                 assignee_id = ?::uuid,
                 planned_start_at = ?::timestamptz,
                 due_at = ?::timestamptz,
                 estimated_seconds = ?,
                 completed_at = ?::timestamptz,
                 custom_data = ?::jsonb,
                 updated_at = pg_catalog.clock_timestamp(),
                 version = version + 1
             WHERE company_id = ?::uuid
               AND id = ?::uuid
               AND version = ?
               AND deleted_at IS NULL
             RETURNING *',
            [
                $task->title,
                $task->description,
                $task->priority,
                $task->projectId,
                $task->sprintId,
                $task->stageId,
                $task->assigneeUserId ?? $task->creatorUserId,
                $task->plannedStartAt?->format(DateTimeImmutable::ATOM),
                $task->dueAt?->format(DateTimeImmutable::ATOM),
                $task->estimatedSeconds->seconds,
                $task->completedAt?->format(DateTimeImmutable::ATOM),
                $customJson,
                $task->companyId,
                $task->id,
                $expectedVersion,
            ],
            false,
        );

        if ($row === null) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'tasks.version_conflict',
                detail: sprintf('Task "%s" version conflict (expected v%d).', $task->id, $expectedVersion),
                context: ['task_id' => $task->id, 'expected_version' => $expectedVersion],
            );
        }

        return $this->hydrate($row);
    }

    public function transitionStatus(Task $task, int $expectedVersion): Task
    {
        $row = $this->connection()->selectOne(
            'UPDATE tasks.tsk_tasks
             SET status = ?,
                 completed_at = ?::timestamptz,
                 updated_at = pg_catalog.clock_timestamp(),
                 version = version + 1
             WHERE company_id = ?::uuid
               AND id = ?::uuid
               AND version = ?
               AND deleted_at IS NULL
             RETURNING *',
            [
                $task->status->value,
                $task->completedAt?->format(DateTimeImmutable::ATOM),
                $task->companyId,
                $task->id,
                $expectedVersion,
            ],
            false,
        );

        if ($row === null) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'tasks.version_conflict',
                detail: sprintf('Task "%s" status transition version conflict (expected v%d).', $task->id, $expectedVersion),
                context: ['task_id' => $task->id, 'expected_version' => $expectedVersion],
            );
        }

        return $this->hydrate($row);
    }

    public function softDelete(string $companyId, string $taskId, int $expectedVersion): int
    {
        $row = $this->connection()->selectOne(
            'UPDATE tasks.tsk_tasks
             SET deleted_at = pg_catalog.clock_timestamp(),
                 updated_at = pg_catalog.clock_timestamp(),
                 version = version + 1
             WHERE company_id = ?::uuid
               AND id = ?::uuid
               AND version = ?
               AND deleted_at IS NULL
             RETURNING version',
            [$companyId, $taskId, $expectedVersion],
            false,
        );

        if ($row === null) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'tasks.version_conflict',
                detail: sprintf('Task "%s" cannot be deleted at expected version v%d.', $taskId, $expectedVersion),
                context: ['task_id' => $taskId, 'expected_version' => $expectedVersion],
            );
        }

        $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);

        return (int) ($data['version'] ?? ($expectedVersion + 1));
    }

    public function findBoardPositions(string $companyId, string $taskId): array
    {
        $rows = $this->connection()->select(
            "SELECT board_id, column_id, rank_key, sprint_id
             FROM boards.board_card_positions
             WHERE company_id = ?::uuid
               AND entity_type = 'tasks.task'
               AND entity_id = ?::uuid
             ORDER BY board_id ASC",
            [$companyId, $taskId],
        );

        $positions = [];
        foreach ($rows as $row) {
            $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);
            $positions[] = [
                'board_id' => (string) ($data['board_id'] ?? ''),
                'column_id' => (string) ($data['column_id'] ?? ''),
                'rank_key' => (string) ($data['rank_key'] ?? ''),
                'sprint_id' => isset($data['sprint_id']) && is_string($data['sprint_id']) ? $data['sprint_id'] : null,
            ];
        }

        return $positions;
    }

    public function spawnFromEventIdempotent(string $companyId, string $eventId, array $tasksToCreate): array
    {
        $preparedTasks = [];
        $plannedIds = [];
        foreach ($tasksToCreate as $task) {
            $taskId = $task->id !== '' ? $task->id : UuidV7::generate();
            $plannedIds[] = $taskId;
            $preparedTasks[] = $task->id !== '' ? $task : new Task(
                id: $taskId,
                companyId: $task->companyId,
                creatorUserId: $task->creatorUserId,
                title: $task->title,
                status: $task->status,
                priority: $task->priority,
                projectId: $task->projectId,
                sprintId: $task->sprintId,
                parentTaskId: $task->parentTaskId,
                stageId: $task->stageId,
                taskTypeId: $task->taskTypeId,
                assigneeUserId: $task->assigneeUserId,
                deptPath: $task->deptPath,
                description: $task->description,
                requiresAcceptance: $task->requiresAcceptance,
                plannedStartAt: $task->plannedStartAt,
                dueAt: $task->dueAt,
                completedAt: $task->completedAt,
                estimatedSeconds: $task->estimatedSeconds,
                loggedSeconds: $task->loggedSeconds,
                customFields: $task->customFields,
                version: $task->version,
                reworkCount: $task->reworkCount,
                createdAt: $task->createdAt,
                updatedAt: $task->updatedAt,
            );
        }
        $plannedJson = json_encode($plannedIds, JSON_THROW_ON_ERROR);

        $conn = $this->connection();
        $receipt = $conn->selectOne(
            'INSERT INTO tasks.tsk_spawn_receipts (company_id, event_id, spawned_task_ids)
             VALUES (?::uuid, ?::uuid, ?::jsonb)
             ON CONFLICT (company_id, event_id)
             DO SELECT FOR UPDATE
             RETURNING spawned_task_ids, (OLD.event_id IS NULL) AS inserted',
            [$companyId, $eventId, $plannedJson],
            false,
        );

        $receiptData = $receipt instanceof stdClass ? (array) $receipt : (is_array($receipt) ? $receipt : []);
        $inserted = (bool) ($receiptData['inserted'] ?? true);
        if (! $inserted) {
            $existingRaw = $receiptData['spawned_task_ids'] ?? '[]';
            $decoded = is_string($existingRaw) ? json_decode($existingRaw, true, 16, JSON_THROW_ON_ERROR) : $existingRaw;

            /** @var list<string> */
            return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
        }

        $createdIds = [];
        foreach ($preparedTasks as $task) {
            $created = $this->create($task);
            $createdIds[] = $created->id;
        }

        return $createdIds;
    }

    private function hydrate(mixed $row): Task
    {
        $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);

        $rawCustom = $data['custom_data'] ?? ($data['custom_fields'] ?? '{}');
        $customFields = [];
        if (is_string($rawCustom) && $rawCustom !== '') {
            try {
                $decoded = json_decode($rawCustom, true, 32, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    /** @var array<string, mixed> $decoded */
                    $customFields = $decoded;
                }
            } catch (JsonException) {
                $customFields = [];
            }
        } elseif (is_array($rawCustom)) {
            /** @var array<string, mixed> $rawCustom */
            $customFields = $rawCustom;
        }

        $estSec = isset($data['estimated_seconds'])
            ? (int) $data['estimated_seconds']
            : (isset($data['estimated_minutes']) ? ((int) $data['estimated_minutes']) * 60 : 0);

        return new Task(
            id: (string) ($data['id'] ?? ''),
            companyId: (string) ($data['company_id'] ?? ''),
            creatorUserId: (string) ($data['author_id'] ?? ($data['creator_user_id'] ?? '')),
            title: (string) ($data['title'] ?? ''),
            status: TaskStatus::tryFrom((string) ($data['status'] ?? 'open')) ?? TaskStatus::Open,
            priority: max(1, min(4, (int) ($data['priority'] ?? 2) ?: 2)),
            projectId: isset($data['project_id']) && is_string($data['project_id']) ? $data['project_id'] : null,
            sprintId: isset($data['sprint_id']) && is_string($data['sprint_id']) ? $data['sprint_id'] : null,
            parentTaskId: isset($data['parent_task_id']) && is_string($data['parent_task_id']) ? $data['parent_task_id'] : null,
            stageId: isset($data['stage_id']) && is_string($data['stage_id']) ? $data['stage_id'] : null,
            taskTypeId: isset($data['task_type_id']) && is_string($data['task_type_id']) ? $data['task_type_id'] : null,
            assigneeUserId: isset($data['assignee_id']) && is_string($data['assignee_id'])
                ? $data['assignee_id']
                : (isset($data['assignee_user_id']) && is_string($data['assignee_user_id']) ? $data['assignee_user_id'] : null),
            deptPath: (string) ($data['dept_path'] ?? 'root'),
            description: isset($data['description']) && is_string($data['description']) ? $data['description'] : null,
            requiresAcceptance: (bool) ($data['requires_acceptance'] ?? false),
            plannedStartAt: isset($data['planned_start_at']) && is_string($data['planned_start_at'])
                ? new DateTimeImmutable($data['planned_start_at'])
                : null,
            dueAt: isset($data['due_at']) && is_string($data['due_at']) ? new DateTimeImmutable($data['due_at']) : null,
            completedAt: isset($data['completed_at']) && is_string($data['completed_at'])
                ? new DateTimeImmutable($data['completed_at'])
                : null,
            estimatedSeconds: DurationSeconds::fromInt(max(0, $estSec)),
            loggedSeconds: DurationSeconds::fromInt(max(0, (int) ($data['logged_seconds'] ?? 0))),
            customFields: $customFields,
            version: max(1, (int) ($data['version'] ?? 1)),
            reworkCount: max(0, (int) ($data['rework_count'] ?? 0)),
            createdAt: isset($data['created_at']) && is_string($data['created_at'])
                ? new DateTimeImmutable($data['created_at'])
                : null,
            updatedAt: isset($data['updated_at']) && is_string($data['updated_at'])
                ? new DateTimeImmutable($data['updated_at'])
                : null,
        );
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
