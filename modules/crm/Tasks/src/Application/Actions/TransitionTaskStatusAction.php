<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\StateMachine\InvalidTransitionException;
use FlexChassis\Kernel\StateMachine\StateMachine;
use FlexChassis\Kernel\StateMachine\TransitionGraph;
use FlexCrm\Modules\Tasks\Domain\Contracts\ChecklistRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\Task;
use FlexCrm\Modules\Tasks\Domain\Enums\TaskStatus;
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
use Illuminate\Database\ConnectionInterface;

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
    /**
     * @param (Closure(): ?ConnectionInterface)|null $dbResolver
     * @param (Closure(string, string, array<string, mixed>, OperationContext): void)|null $outboxPublisher
     */
    public function __construct(
        private TaskRepository $tasks,
        private ChecklistRepository $checklists,
        private StateMachineSqlGuard $sqlGuard = new StateMachineSqlGuard(),
        private ?Closure $dbResolver = null,
        private ?Closure $outboxPublisher = null,
    ) {}

    #[\NoDiscard]
    public function execute(TransitionTaskStatusInput $in, OperationContext $ctx): TransitionTaskStatusOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'tasks.active_company_required',
            detail: 'Transitioning a task requires an active company.',
        );

        $taskId = strtolower(trim($in->taskId));
        $task = $this->tasks->findById($companyId, $taskId, forUpdate: true);
        if ($task === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'tasks.task_not_found',
                detail: sprintf('Task "%s" was not found.', $taskId),
                context: ['task_id' => $taskId],
            );
        }

        if ($task->version !== $in->expectedVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'tasks.version_conflict',
                detail: sprintf('Task "%s" version conflict: expected v%d, actual v%d.', $taskId, $in->expectedVersion, $task->version),
                context: ['task_id' => $taskId, 'expected_version' => $in->expectedVersion],
            );
        }

        if ($in->targetStatus === TaskStatus::Done) {
            $checklist = $this->checklists->findByTask($companyId, $task->id);
            $checklist->assertAllMandatoryCompleted();
        }

        $previousStatus = $task->status->value;
        $conn = $this->dbResolver !== null ? ($this->dbResolver)() : null;
        $machine = new StateMachine(
            graph: TransitionGraph::fromArray(TaskStatus::transitionGraph()),
            sqlGuard: $this->sqlGuard,
            allowedTablesOrConnection: ['tasks.tsk_tasks'],
            connectionOrStateReader: $conn,
            stateReaderOrGucName: static fn (object $entity): string => $entity instanceof Task
                ? $entity->status->value
                : TaskStatus::Open->value,
            gucName: 'flexcrm.fsm_guard_token',
        );

        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeImmutable::ATOM);

        try {
            /** @var Task $saved */
            $saved = $machine->fire(
                $task,
                $in->targetStatus->value,
                function () use ($task, $in): Task {
                    $updated = $task->withStatus(
                        $in->targetStatus,
                        $in->targetStatus === TaskStatus::Done ? new DateTimeImmutable('now', new DateTimeZone('UTC')) : null,
                    );

                    return $this->tasks->transitionStatus($updated, $in->expectedVersion);
                },
            );
        } catch (InvalidTransitionException) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'tasks.invalid_transition',
                detail: sprintf(
                    'Transition from "%s" to "%s" is not permitted for task "%s".',
                    $previousStatus,
                    $in->targetStatus->value,
                    $task->id,
                ),
                context: [
                    'task_id' => $task->id,
                    'from_status' => $previousStatus,
                    'target_status' => $in->targetStatus->value,
                ],
            );
        }

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)('tasks.task.status_changed.v1', $saved->id, [
                'task_id' => $saved->id,
                'from_status' => $previousStatus,
                'to_status' => $saved->status->value,
                'version' => $saved->version,
                'reason' => $in->reason,
            ], $ctx);
        }

        return new TransitionTaskStatusOutput(
            taskId: $saved->id,
            previousStatus: $previousStatus,
            currentStatus: $saved->status->value,
            newVersion: $saved->version,
            transitionedAtIso8601: $now,
        );
    }
}
