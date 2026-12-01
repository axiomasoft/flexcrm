<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Actions;

use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskParticipantRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskQuota;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;

final readonly class AddCoassigneeAction
{
    public function __construct(
        private TaskAccess $access,
        private TaskQuota $quota,
        private TaskParticipantRepository $participants,
        private TaskEventPublisher $events,
    ) {}

    public function execute(string $taskId, string $user): bool
    {
        $snapshot = $this->access->snapshot($taskId);
        $grant = $this->access->authorize($snapshot, 'tsk.task.edit');
        $limit = $this->quota->limit($grant, 'tasks.max_coassignees');

        return $this->access->withLockedTask($snapshot, $grant, function (TaskSnapshot $task) use ($grant, $user, $limit): bool {
            if (in_array($user, $task->coassigneeIds, true)) {
                return false;
            }
            TaskQuota::assertRoom($this->participants->countCoassignees($task->companyId, $task->id), $limit);
            $this->participants->addCoassignee($task->companyId, $task->id, $user, $grant->actorId);
            $this->events->publish('tsk.coassignee.added', $task->id, $task->version, ['user_id' => $user]);

            return true;
        });
    }
}
