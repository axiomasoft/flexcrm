<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Application\Dtos\ApplyTaskScheduleInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\PreviewTaskScheduleRepository;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.schedule.apply', mutation: true, idempotency: IdempotencyPolicy::REQUIRED, summary: 'Apply a previewed task schedule plan atomically')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/{id}/schedule/apply', successStatus: 200)]
#[RequiresPermission('tasks.task.edit')]
#[RequiresEntitlement(featureKey: 'tasks.recurrence_dependencies_kpi.enabled')]
final readonly class ApplyTaskScheduleAction
{
    public function __construct(
        private ScopedDatabasePort $db,
        private PreviewTaskScheduleRepository $repository,
    ) {}

    /**
     * @param (callable(array<string, mixed>): bool)|null $canWrite
     */
    #[\NoDiscard]
    public function execute(#[FromRoute] ApplyTaskScheduleInput $in, OperationContext $ctx, ?callable $canWrite = null): TasksPayloadOutput
    {
        $taskId = PlanningInputMapper::requireUuid($in->id);
        if (trim($in->planToken) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'protocol.invalid_input', 'planToken is required.');
        }

        $companyId = $ctx->activeCompanyId->toString();
        $accessCheck = $canWrite ?? static fn (array $task): bool => $task['company_id'] === $companyId;

        $result = $this->db->run(fn (): array => $this->repository->apply(
            $companyId,
            $taskId,
            $in->planToken,
            $in->expectedVersions,
            $ctx->idempotencyKey,
            $accessCheck,
        ));

        return new TasksPayloadOutput(['updated' => $result['updated']]);
    }
}
