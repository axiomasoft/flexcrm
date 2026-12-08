<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Actions;

use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskStateMachine;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRules;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;

final readonly class TransitionTaskAction
{
    public function __construct(
        private TaskAccess $access,
        private TaskStateMachine $machine,
        private TaskEventPublisher $events,
    ) {}

    /** @return array{id: string, status: string, version: int} */
    public function execute(string $id, TaskTransition $action, ?string $reason = null, ?int $version = null): array
    {
        $actor = $this->access->actor();
        $snapshot = $this->access->snapshot($id);
        $grant = $this->authorize($snapshot, $actor, $action);

        return $this->access->withLockedTask($snapshot, $grant, function (TaskSnapshot $task) use ($grant, $action, $reason, $version): array {
            if ($version !== null && $task->version !== $version) {
                throw TaskRuleViolation::conflict('stale_version', 'The task changed. Refresh and retry.');
            }
            $nextVersion = $this->applyLocked($task, $action, $grant, $reason);

            return ['id' => $task->id, 'status' => $action->target(), 'version' => $nextVersion];
        });
    }

    public function authorize(TaskSnapshot $task, string $actor, TaskTransition $action): PreparedAuthorization
    {
        TaskRules::assertAssignee($task, $actor, $action);

        return $action->reviewDecision()
            ? $this->access->authorizeReview($task, $actor)
            : $this->access->authorize($task, match ($action) {
                TaskTransition::Submit => 'tsk.task.submit',
                TaskTransition::Complete => 'tsk.task.complete',
                default => 'tsk.task.edit',
            });
    }

    public function applyLocked(TaskSnapshot $task, TaskTransition $action, PreparedAuthorization $grant, ?string $reason): int
    {
        $canAccept = in_array($grant->permission, ['tasks.task.accept', 'tsk.task.accept'], true);
        TaskRules::assertTransition($task, $grant->actorId, $action, $canAccept, $reason);
        $nextVersion = $this->machine->fire($task, $action, $reason === null ? null : trim($reason));
        foreach ($action->events() as $event) {
            $this->events->publish($event, $task->id, $nextVersion, [
                'assignee_id' => $task->assigneeId,
                'from_status' => $task->status,
                'status' => $action->target(),
                'action' => $action->value,
            ]);
        }

        return $nextVersion;
    }
}
