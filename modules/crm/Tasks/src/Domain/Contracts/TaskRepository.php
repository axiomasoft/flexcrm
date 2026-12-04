<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Contracts;

use FlexCrm\Modules\Tasks\Domain\Entities\Task;

/**
 * Persistence contract for `tasks.tsk_tasks` and board-position read projections (`CF-17`).
 */
interface TaskRepository
{
    #[\NoDiscard]
    public function findById(string $companyId, string $taskId, bool $forUpdate = false): ?Task;

    /**
     * @param array{
     *     query?: ?string,
     *     project_id?: ?string,
     *     status?: ?string,
     *     assignee_user_id?: ?string
     * } $filters
     * @return list<Task>
     */
    #[\NoDiscard]
    public function search(string $companyId, array $filters, int $limit = 50, ?string $afterId = null): array;

    #[\NoDiscard]
    public function create(Task $task): Task;

    #[\NoDiscard]
    public function updateWithOcc(Task $task, int $expectedVersion): Task;

    #[\NoDiscard]
    public function transitionStatus(Task $task, int $expectedVersion): Task;

    #[\NoDiscard]
    public function softDelete(string $companyId, string $taskId, int $expectedVersion): int;

    /**
     * Reads independent card positions across boards (e.g. project board and personal plan)
     * from `boards.board_card_positions` without mutating `tasks.tsk_tasks`.
     *
     * @return list<array{board_id: string, column_id: string, rank_key: string, sprint_id: ?string}>
     */
    #[\NoDiscard]
    public function findBoardPositions(string $companyId, string $taskId): array;

    /**
     * Idempotently materializes tasks from an outbox event using PG 19 `ON CONFLICT DO SELECT`.
     *
     * @param list<Task> $tasksToCreate
     * @return list<string> Spawned (or already-spawned) task UUIDs
     */
    #[\NoDiscard]
    public function spawnFromEventIdempotent(string $companyId, string $eventId, array $tasksToCreate): array;
}
