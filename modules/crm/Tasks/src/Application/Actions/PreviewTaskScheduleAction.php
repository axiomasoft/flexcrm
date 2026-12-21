<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Application\Dtos\PreviewTaskScheduleInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\PreviewTaskScheduleRepository;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.schedule.preview', mutation: false, idempotency: IdempotencyPolicy::NONE, summary: 'Preview task schedule and dependency chain impacts')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/schedule/preview', successStatus: 200)]
#[RequiresPermission('tasks.task.view')]
#[RequiresEntitlement(featureKey: 'tasks.recurrence_dependencies_kpi.enabled')]
final readonly class PreviewTaskScheduleAction
{
    public function __construct(
        private ScopedDatabasePort $db,
        private PreviewTaskScheduleRepository $repository,
    ) {}

    /**
     * @param (callable(array<string, mixed>): bool)|null $canRead
     */
    #[\NoDiscard]
    public function execute(PreviewTaskScheduleInput $in, OperationContext $ctx, ?callable $canRead = null): TasksPayloadOutput
    {
        $taskId = PlanningInputMapper::requireUuid($in->taskId);
        $plannedStartAt = $in->resolvedPlannedStartAt();
        $estimatedSeconds = $in->resolvedEstimatedSeconds();
        if ($plannedStartAt === '' || $estimatedSeconds === null || $estimatedSeconds < 0) {
            throw new DomainProblem(ProblemCategory::Validation, 'protocol.invalid_input', 'plannedStartAt and non-negative estimatedSeconds are required.');
        }

        $companyId = $ctx->activeCompanyId->toString();
        $accessCheck = $canRead ?? static fn (array $task): bool => $task['company_id'] === $companyId;

        $result = $this->db->run(fn (): array => $this->repository->preview(
            $companyId,
            $taskId,
            $plannedStartAt,
            $estimatedSeconds,
            $in->zone,
            $accessCheck,
        ));

        return new TasksPayloadOutput($result);
    }
}
