<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Actions;

use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;

final readonly class ReadTaskAction
{
    public function __construct(private TaskAccess $access, private FieldPolicyEnforcerPort $projection, private TaskRepository $tasks) {}

    /** @return array<string, mixed> */
    public function execute(string $id): array
    {
        $snapshot = $this->access->snapshot($id);
        $grant = $this->access->authorize($snapshot, 'tsk.task.view', input: null, fields: ListTasksAction::FIELDS);
        $row = $this->access->withLockedTask($snapshot, $grant, fn (TaskSnapshot $task): array =>
            $this->tasks->details($task->companyId, $task->id));

        return $this->projection->projectRead($grant->fields, $row);
    }
}
