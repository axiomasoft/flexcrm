<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\StopTaskTimerInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\TimeLog\Actions\StopTimerAction;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.timer.stop', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Stop the active work timer on a task')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/{id}/timers/stop', successStatus: 201)]
#[RequiresPermission('tsk.task.edit')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class StopTaskTimerAction
{
    public function __construct(private StopTimerAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] StopTaskTimerInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        return new TasksPayloadOutput($this->action->execute(strtolower($in->id)));
    }
}
