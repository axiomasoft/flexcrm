<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\DeleteTaskInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\DeleteTaskAction as LegacyDeleteTaskAction;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.task.delete', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Delete a task')]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/tasks/tasks/{id}', successStatus: 204)]
#[RequiresPermission('tsk.task.delete')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class DeleteTaskAction
{
    public function __construct(private LegacyDeleteTaskAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] DeleteTaskInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $this->action->execute(strtolower($in->id), $in->version);

        return new TasksPayloadOutput([]);
    }
}
