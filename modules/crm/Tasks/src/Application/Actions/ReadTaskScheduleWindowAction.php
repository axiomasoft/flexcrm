<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCMS\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\PreviewTaskScheduleRepository;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.schedule.read_window', mutation: false, idempotency: IdempotencyPolicy::NONE, summary: 'Read visible tasks and dependencies in a Gantt schedule window')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/schedule-window', successStatus: 200)]
#[RequiresPermission('tasks.task.view')]
#[RequiresEntitlement(featureKey: 'tasks.recurrence_dependencies_kpi.enabled')]
final readonly class ReadTaskScheduleWindowAction
{
    public function __construct(
        private ScopedDatabasePort $db,
        private PreviewTaskScheduleRepository $repository,
    ) {}

    /**
     * @param array{projectId?: ?string, from: string, until: string, q?: ?string, status?: ?string, cursor?: ?string, limit?: int} $params
     * @param (callable(array<string, mixed>): bool)|null $canRead
     */
    #[\NoDiscard]
    public function execute(array $params, OperationContext $ctx, ?callable $canRead = null): TasksPayloadOutput
    {
        $companyId = $ctx->activeScopeId->toString();
        $accessCheck = $canRead ?? static fn (array $task): bool => $task['company_id'] === $companyId;

        $page = $this->db->run(fn (): array => $this->repository->readWindow(
            $companyId,
            $params['projectId'] ?? null,
            (string) ($params['from'] ?? '1970-01-01T00:00:00Z'),
            (string) ($params['until'] ?? '2100-01-01T00:00:00Z'),
            $params['q'] ?? null,
            $params['status'] ?? null,
            $params['cursor'] ?? null,
            (int) ($params['limit'] ?? 50),
            $accessCheck,
        ));

        return new TasksPayloadOutput($page);
    }
}
