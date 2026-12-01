<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Actions;

use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskParticipantRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;

final readonly class SetTaskWatcherAction
{
    public function __construct(private TaskAccess $access, private TaskParticipantRepository $participants) {}

    public function execute(string $taskId, string $user, bool $watching): void
    {
        $task = $this->access->snapshot($taskId);
        $grant = $this->access->authorize($task, 'tsk.task.edit');
        $this->access->withLockedTask($task, $grant, fn (TaskSnapshot $locked) =>
            $this->participants->setWatcher($locked->companyId, $locked->id, $user, $watching));
    }
}
