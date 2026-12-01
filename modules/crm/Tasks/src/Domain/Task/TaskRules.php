<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Task;

final class TaskRules
{
    public static function assertAssignee(TaskSnapshot $task, string $actor, TaskTransition $action): void
    {
        if ($action->assigneeOnly() && $actor !== $task->assigneeId) {
            throw new TaskRuleViolation('tsk_assignee_only', 403, 'Only the task assignee may submit or complete this task.');
        }
    }

    public static function assertTransition(
        TaskSnapshot $task, string $actor, TaskTransition $action, bool $canAccept, ?string $rejectReason,
    ): void {
        self::assertAssignee($task, $actor, $action);
        if ($action->reviewDecision() && $actor !== $task->authorId && !$canAccept) {
            throw new TaskRuleViolation('authorization_denied', 403, 'A review decision requires task acceptance authority.');
        }
        if ($action === TaskTransition::Reject && trim($rejectReason ?? '') === '') {
            throw new TaskRuleViolation('validation_failed', 422, 'A rejection reason is required.');
        }
        if (!in_array($task->status, $action->sources(), true)
            || ($action === TaskTransition::Complete && $task->requiresAcceptance)) {
            throw new TaskRuleViolation('tsk_invalid_transition', 409, 'The requested task transition is unavailable.');
        }
    }

    public static function assertChecklistEditor(TaskSnapshot $task, string $actor): void
    {
        if ($actor !== $task->authorId && $actor !== $task->assigneeId && !in_array($actor, $task->coassigneeIds, true)) {
            throw new TaskRuleViolation('authorization_denied', 403, 'Checklist changes require a task participant.');
        }
    }
}
