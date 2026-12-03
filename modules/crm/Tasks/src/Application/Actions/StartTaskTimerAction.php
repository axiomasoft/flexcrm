<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\StartTaskTimerInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\TimeLog\Actions\StartTimerAction;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.timer.start', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Start a work timer on a task')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/{id}/timers/start', successStatus: 201)]
#[RequiresPermission('tsk.task.edit')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class StartTaskTimerAction
{
    public function __construct(private StartTimerAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] StartTaskTimerInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $timer = $this->action->execute(strtolower($in->id), $in->autoStopPrevious);

        return new TasksPayloadOutput([
            'id' => $timer->id,
            'task_id' => $timer->taskId,
            'started_at' => $timer->startedAt->format('Y-m-d\TH:i:s.uP'),
        ]);
    }
}
