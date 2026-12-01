<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Actions;

use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskFieldPaths;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;

final readonly class ReadTaskAction
{
    public function __construct(private TaskAccess $access, private FieldPolicyEnforcerPort $projection, private TaskRepository $tasks) {}

    /** @return array<string, mixed> */
    public function execute(string $id): array
    {
        $snapshot = $this->access->snapshot($id);
        $grant = $this->access->authorize($snapshot, 'tsk.task.view', input: null, fields: ListTasksAction::FIELDS);
        $details = fn (TaskSnapshot $task): array => $this->tasks->details($task->companyId, $task->id);
        $row = $this->access->withLockedTask($snapshot, $grant, $details);
        $paths = array_values(array_unique([...ListTasksAction::FIELDS, ...TaskFieldPaths::forRecord($row)]));
        if ($paths !== ListTasksAction::FIELDS) {
            $grant = $this->access->authorize($snapshot, 'tsk.task.view', input: null, fields: $paths);
            // Recheck the version and resource scope after resolving the custom paths at Tx0.
            $row = $this->access->withLockedTask($snapshot, $grant, $details);
        }

        return $this->projection->projectRead($grant->fields, $row);
    }
}
