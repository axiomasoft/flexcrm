<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Checklist\Actions;

use FlexCrm\Modules\Tasks\Application\Checklist\Ports\ChecklistRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRules;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;

final readonly class ToggleChecklistItemAction
{
    public function __construct(private TaskAccess $access, private ChecklistRepository $items) {}

    public function execute(string $taskId, string $itemId, ?bool $completed = null): bool
    {
        $actor = $this->access->actor();
        $snapshot = $this->access->snapshot($taskId);
        TaskRules::assertChecklistEditor($snapshot, $actor);
        $grant = $this->access->authorize($snapshot, 'tsk.task.edit', asAuthor: $actor === $snapshot->authorId);

        return $this->access->withLockedTask($snapshot, $grant, function (TaskSnapshot $task) use ($actor, $itemId, $completed): bool {
            TaskRules::assertChecklistEditor($task, $actor);

            return $this->items->toggle($task->companyId, $task->id, $itemId, $actor, $completed);
        });
    }
}
