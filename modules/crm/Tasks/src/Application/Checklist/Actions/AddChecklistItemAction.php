<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Checklist\Actions;

use FlexCrm\Modules\Tasks\Application\Checklist\Ports\ChecklistRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskQuota;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;

final readonly class AddChecklistItemAction
{
    public function __construct(private TaskAccess $access, private TaskQuota $quota, private ChecklistRepository $items) {}

    public function execute(string $taskId, string $title, int $position = 0): string
    {
        if (trim($title) === '') {
            throw TaskRuleViolation::invalidInput('A checklist title is required.', 'validation_failed');
        }
        $snapshot = $this->access->snapshot($taskId);
        $grant = $this->access->authorize($snapshot, 'tsk.task.edit');
        $limit = $this->quota->limit($grant, 'tasks.max_checklist_items');

        return $this->access->withLockedTask($snapshot, $grant, function (TaskSnapshot $task) use ($title, $position, $limit): string {
            TaskQuota::assertRoom($this->items->count($task->companyId, $task->id), $limit);

            return $this->items->add($task->companyId, $task->id, trim($title), $position);
        });
    }
}
