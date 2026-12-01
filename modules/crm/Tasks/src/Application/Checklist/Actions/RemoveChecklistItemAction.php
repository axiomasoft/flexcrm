<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Checklist\Actions;

use FlexCrm\Modules\Tasks\Application\Checklist\Ports\ChecklistRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;

final readonly class RemoveChecklistItemAction
{
    public function __construct(private TaskAccess $access, private ChecklistRepository $items) {}

    public function execute(string $taskId, string $itemId): void
    {
        $snapshot = $this->access->snapshot($taskId);
        $grant = $this->access->authorize($snapshot, 'tsk.task.edit');
        $this->access->withLockedTask($snapshot, $grant, fn (TaskSnapshot $task) => $this->items->remove($task->companyId, $task->id, $itemId));
    }
}
