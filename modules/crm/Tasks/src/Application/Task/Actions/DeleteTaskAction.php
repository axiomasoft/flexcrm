<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Actions;

use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;

final readonly class DeleteTaskAction
{
    public function __construct(private TaskAccess $access, private TaskRepository $tasks, private TaskEventPublisher $events) {}

    public function execute(string $id, int $version): void
    {
        $snapshot = $this->access->snapshot($id);
        $grant = $this->access->authorize($snapshot, 'tsk.task.delete');
        $this->access->withLockedTask($snapshot, $grant, function (TaskSnapshot $task) use ($version): void {
            if ($task->version !== $version) {
                throw TaskRuleViolation::conflict('stale_version', 'The task changed. Refresh and retry.');
            }
            $nextVersion = $this->tasks->delete($task);
            $this->events->publish('tsk.task.deleted', $task->id, $nextVersion, []);
        });
    }
}
