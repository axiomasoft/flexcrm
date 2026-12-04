<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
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

final readonly class DeleteTaskInput
{
    public function __construct(
        #[FromRoute('taskId')]
        public string $taskId,
        public int $expectedVersion,
    ) {}
}

final readonly class DeleteTaskOutput
{
    public function __construct(
        public string $taskId,
        public int $version,
        public bool $deleted,
    ) {}
}

#[Operation(
    id: 'tasks.tasks.delete',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Soft-delete a task after mandatory two-phase ConfirmationGate HITL approval',
)]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/tasks/{taskId}', successStatus: 204)]
#[ExposeWire(path: '/internal/v1/tasks/tasks/delete', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'tasks_delete_task',
    description: 'Delete a task (requires mandatory two-phase ConfirmationGate HITL ticket with at1: prefix).',
    readOnlyHint: false,
    destructiveHint: true,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'tasks.core.enabled')]
#[RequiresPermission('tasks.task.delete', resourceParam: 'taskId', entityType: 'tasks.task')]
final readonly class DeleteTaskAction
{
    /**
     * @param (Closure(string, string, array<string, mixed>, OperationContext): void)|null $outboxPublisher
     */
    public function __construct(
        private TaskRepository $tasks,
        private ?Closure $outboxPublisher = null,
    ) {}

    #[\NoDiscard]
    public function execute(DeleteTaskInput $in, OperationContext $ctx): DeleteTaskOutput
    {
        // Fail closed unless a two-phase ConfirmationGate ticket (`at1:...`) is present
        if ($ctx->idempotencyKey === null || ! str_starts_with($ctx->idempotencyKey, 'at1:')) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'tasks.confirmation_required',
                detail: 'Deleting a task requires a valid two-phase ConfirmationGate ticket (at1:).',
                httpStatusOverride: 428,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'tasks.active_company_required',
            detail: 'Deleting a task requires an active company.',
        );

        $taskId = strtolower(trim($in->taskId));
        $existing = $this->tasks->findById($companyId, $taskId, forUpdate: true);
        if ($existing === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'tasks.task_not_found',
                detail: sprintf('Task "%s" was not found.', $taskId),
                context: ['task_id' => $taskId],
            );
        }

        $newVersion = $this->tasks->softDelete($companyId, $existing->id, $in->expectedVersion);

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)('tasks.task.deleted.v1', $existing->id, [
                'task_id' => $existing->id,
                'version' => $newVersion,
            ], $ctx);
        }

        return new DeleteTaskOutput(
            taskId: $existing->id,
            version: $newVersion,
            deleted: true,
        );
    }
}
