<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Pg;

use Closure;
use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Domain\Contracts\DependencyGraphRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\TaskDependency;
use FlexCrm\Modules\Tasks\Domain\Enums\DependencyType;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\LagWorkMinutes;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * PostgreSQL 19 DAG repository using native `WITH RECURSIVE ... CYCLE` traversal
 * across `tasks.tsk_dependencies` (`FS | SS | FF | SF` + `lag_work_minutes`).
 */
final readonly class PgDependencyGraphRepository implements DependencyGraphRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    public function listByTask(string $companyId, string $taskId): array
    {
        $rows = $this->connection()->select(
            'SELECT * FROM tasks.tsk_dependencies
             WHERE company_id = ?::uuid
               AND (predecessor_task_id = ?::uuid OR successor_task_id = ?::uuid)
             ORDER BY id ASC',
            [$companyId, $taskId, $taskId],
        );

        $edges = [];
        foreach ($rows as $row) {
            $edges[] = $this->hydrate($row);
        }

        return $edges;
    }

    public function listByCompany(string $companyId): array
    {
        $rows = $this->connection()->select(
            'SELECT * FROM tasks.tsk_dependencies
             WHERE company_id = ?::uuid
             ORDER BY id ASC',
            [$companyId],
        );

        $edges = [];
        foreach ($rows as $row) {
            $edges[] = $this->hydrate($row);
        }

        return $edges;
    }

    public function wouldCreateCycle(string $companyId, string $predecessorTaskId, string $successorTaskId): bool
    {
        if (strtolower(trim($predecessorTaskId)) === strtolower(trim($successorTaskId))) {
            return true;
        }

        $row = $this->connection()->selectOne(
            <<<'SQL'
            WITH RECURSIVE walk(node_id) AS (
                VALUES (?::uuid)
                UNION ALL
                SELECT d.successor_task_id
                FROM tasks.tsk_dependencies d
                JOIN walk w ON d.predecessor_task_id = w.node_id
                WHERE d.company_id = ?::uuid
            ) CYCLE node_id SET is_cycle USING path
            SELECT 1 AS hit
            FROM walk
            WHERE node_id = ?::uuid OR is_cycle
            LIMIT 1
            SQL,
            [$successorTaskId, $companyId, $predecessorTaskId],
            false,
        );

        return $row !== null;
    }

    public function upsertDependency(TaskDependency $dependency): TaskDependency
    {
        $row = $this->connection()->selectOne(
            'INSERT INTO tasks.tsk_dependencies (
                id, company_id, project_id, predecessor_task_id, successor_task_id,
                dependency_type, lag_minutes, lag_work_minutes
             ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid,
                ?, ?, ?
             )
             ON CONFLICT (company_id, predecessor_task_id, successor_task_id)
             DO UPDATE SET
                dependency_type = EXCLUDED.dependency_type,
                lag_minutes = EXCLUDED.lag_minutes,
                lag_work_minutes = EXCLUDED.lag_work_minutes
             RETURNING *',
            [
                $dependency->id,
                $dependency->companyId,
                $dependency->projectId,
                $dependency->predecessorTaskId,
                $dependency->successorTaskId,
                $dependency->dependencyType->value,
                $dependency->lagWorkMinutes->minutes,
                $dependency->lagWorkMinutes->minutes,
            ],
            false,
        );

        return $row !== null ? $this->hydrate($row) : $dependency;
    }

    private function hydrate(mixed $row): TaskDependency
    {
        $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);

        $lag = (int) ($data['lag_work_minutes'] ?? ($data['lag_minutes'] ?? 0));

        return new TaskDependency(
            id: (string) ($data['id'] ?? ''),
            companyId: (string) ($data['company_id'] ?? ''),
            predecessorTaskId: (string) ($data['predecessor_task_id'] ?? ''),
            successorTaskId: (string) ($data['successor_task_id'] ?? ''),
            dependencyType: DependencyType::fromInput((string) ($data['dependency_type'] ?? 'FS')),
            lagWorkMinutes: LagWorkMinutes::fromInt($lag),
            projectId: isset($data['project_id']) && is_string($data['project_id']) ? $data['project_id'] : null,
            createdAt: isset($data['created_at']) && is_string($data['created_at'])
                ? new DateTimeImmutable($data['created_at'])
                : null,
        );
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
