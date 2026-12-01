<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\ScheduleTaskDeadlines;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskFieldPaths;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;

final readonly class UpdateTaskAction
{
    public function __construct(
        private TaskAccess $access,
        private AccessPipelinePort $pipeline,
        private TaskRepository $tasks,
        private ScheduleTaskDeadlines $deadlines,
    ) {}

    /** @param array<string, mixed> $fields @return array{id: string, version: int} */
    public function execute(string $id, int $version, array $fields): array
    {
        $snapshot = $this->access->snapshot($id);
        $asAuthor = array_key_exists('requires_acceptance', $fields);
        $paths = TaskFieldPaths::forRecord($fields);
        $grant = $this->access->authorize($snapshot, 'tsk.task.edit', $fields, $paths, asAuthor: $asAuthor);
        $facts = [];
        foreach (['department_id' => 'department_id', 'project_id' => 'pipeline_id', 'stage_id' => 'stage'] as $field => $fact) {
            if (array_key_exists($field, $fields)) {
                $facts[$fact] = $fields[$field];
            }
        }
        $destination = $facts === [] ? null
            : $this->access->authorize($snapshot, 'tsk.task.edit', $fields, $paths, asAuthor: $asAuthor, destination: $facts);

        return $this->access->withLockedTask($snapshot, $grant, function (TaskSnapshot $task) use ($version, $fields, $destination): array {
            if ($task->version !== $version || $task->isClosed()) {
                throw TaskRuleViolation::conflict('stale_version', 'The task changed or is closed.');
            }
            if (array_key_exists('requires_acceptance', $fields)) {
                if ($this->access->actor() !== $task->authorId) {
                    throw TaskRuleViolation::denied('authorization_denied', 'Only the task author can change acceptance requirements.');
                }
                if ($task->status !== 'open') {
                    throw TaskRuleViolation::conflict('tsk_invalid_transition', 'Acceptance requirements are fixed once work starts.');
                }
            }
            $write = fn (): array => $this->update($task, $fields);

            return $destination === null ? $write() : $this->pipeline->execute($destination, $write);
        });
    }

    /** @param array<string, mixed> $fields @return array{id: string, version: int} */
    private function update(TaskSnapshot $task, array $fields): array
    {
        $updated = $this->tasks->update($task, $fields);
        if ($updated->dueAt != $task->dueAt) {
            $this->deadlines->schedule($updated, new DateTimeImmutable());
        }

        return ['id' => $updated->id, 'version' => $updated->version];
    }
}
