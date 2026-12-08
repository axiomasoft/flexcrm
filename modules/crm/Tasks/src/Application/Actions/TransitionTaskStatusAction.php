<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Application\Task\Actions\TransitionTaskAction;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskStatusEvents;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskStatusTransitionAdmission;
use FlexCrm\Modules\Tasks\Domain\Contracts\ChecklistRepository;
use FlexCrm\Modules\Tasks\Domain\Enums\TaskStatus;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class TransitionTaskStatusInput
{
    public function __construct(
        #[FromRoute('taskId')]
        public string $taskId,
        public TaskStatus $targetStatus,
        public int $expectedVersion,
        public ?string $reason = null,
    ) {}
}

final readonly class TransitionTaskStatusOutput
{
    public function __construct(
        public string $taskId,
        public string $previousStatus,
        public string $currentStatus,
        public int $newVersion,
        public string $transitionedAtIso8601,
    ) {}
}

#[Operation(
    id: 'tasks.tasks.transition_status',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Transition a task status under StateMachineSqlGuard, OCC, and DoD checklist verification',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/{taskId}/transition')]
#[ExposeWire(path: '/internal/v1/tasks/tasks/transition-status', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'tasks_transition_task_status',
    description: 'Transition a task to a target status under StateMachineSqlGuard, OCC, and mandatory DoD checklist check.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'tasks.core.enabled')]
#[RequiresPermission('tasks.task.transition', resourceParam: 'taskId', entityType: 'tasks.task')]
final readonly class TransitionTaskStatusAction
{
    public function __construct(
        private TaskStatusTransitionAdmission $admission,
        private TransitionTaskAction $transitions,
        private ChecklistRepository $checklists,
        private TaskStatusEvents $events,
    ) {}

    #[\NoDiscard]
    public function execute(TransitionTaskStatusInput $in, OperationContext $ctx): TransitionTaskStatusOutput
    {
        [$task, $grant] = $this->admission->locked($in, $ctx);
        $action = TaskTransition::between($task->status, $in->targetStatus->value);
        if ($action === null) {
            throw new DomainProblem(ProblemCategory::Conflict, 'tasks.invalid_transition', 'The requested task transition is unavailable.');
        }
        if ($in->targetStatus === TaskStatus::Done) {
            $this->checklists->findByTask($task->companyId, $task->id)->assertAllMandatoryCompleted();
        }
        try {
            $version = $this->transitions->applyLocked($task, $action, $grant, $in->reason);
        } catch (TaskRuleViolation $error) {
            [$category, $code] = match ($error->status) {
                403 => [ProblemCategory::Authorization, 'tasks.transition_denied'],
                422 => [ProblemCategory::Validation, 'tasks.invalid_transition_input'],
                default => [ProblemCategory::Conflict, 'tasks.invalid_transition'],
            };
            throw new DomainProblem($category, $code, $error->getMessage(), previous: $error);
        }
        $this->events->statusChanged($task, $action->target(), $version, $in->reason, $ctx);

        return new TransitionTaskStatusOutput(
            taskId: $task->id, previousStatus: $task->status, currentStatus: $action->target(), newVersion: $version,
            transitionedAtIso8601: (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeImmutable::ATOM),
        );
    }
}
