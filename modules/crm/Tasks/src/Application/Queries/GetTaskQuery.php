<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use FlexCrm\Modules\Tasks\Application\Dtos\GetTaskInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\ReadTaskAction;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.task.get', mutation: false, summary: 'Get task details by ID')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/tasks/{id}')]
#[ExposeMcp(name: 'tasks_get_task', description: 'Retrieve task details by task UUID.', readOnlyHint: true)]
#[RequiresPermission('tsk.task.view')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class GetTaskQuery
{
    public function __construct(private ReadTaskAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] GetTaskInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        return new TasksPayloadOutput($this->action->execute(strtolower($in->id)));
    }
}
