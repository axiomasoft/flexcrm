<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Actions;

use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskParticipantRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;

final readonly class RemoveCoassigneeAction
{
    public function __construct(
        private TaskAccess $access,
        private TaskParticipantRepository $participants,
        private TaskEventPublisher $events,
    ) {}

    public function execute(string $taskId, string $user): void
    {
        $task = $this->access->snapshot($taskId);
        $grant = $this->access->authorize($task, 'tsk.task.edit');
        $this->access->withLockedTask($task, $grant, function (TaskSnapshot $locked) use ($user): void {
            if ($this->participants->removeCoassignee($locked->companyId, $locked->id, $user)) {
                $this->events->publish('tsk.coassignee.removed', $locked->id, $locked->version, ['user_id' => $user]);
            }
        });
    }
}
