<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dependency\Actions\UnlinkTaskDependencyAction;
use FlexCrm\Modules\Tasks\Application\Dependency\Services\TaskDependencyService;
use FlexCrm\Modules\Tasks\Application\Dtos\DeleteTaskDependencyInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.dependency.delete', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Unlink a task dependency')]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/tasks/{id}/dependencies/{successor}', successStatus: 204)]
#[RequiresPermission(TaskDependencyService::PERMISSION)]
#[RequiresEntitlement(featureKey: 'tasks.recurrence_dependencies_kpi.enabled')]
final readonly class DeleteTaskDependencyAction
{
    public function __construct(private UnlinkTaskDependencyAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] DeleteTaskDependencyInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $this->action->execute(strtolower($in->id), strtolower($in->successor));

        return new TasksPayloadOutput([]);
    }
}
