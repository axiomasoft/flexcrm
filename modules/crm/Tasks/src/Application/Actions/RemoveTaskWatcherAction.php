<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\RemoveTaskParticipantInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\SetTaskWatcherAction;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.participant.remove_watcher', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Remove a watcher from a task')]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/tasks/{id}/watchers/{user}', successStatus: 204)]
#[RequiresPermission('tsk.task.edit')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class RemoveTaskWatcherAction
{
    public function __construct(private SetTaskWatcherAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] RemoveTaskParticipantInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $this->action->execute(strtolower($in->id), strtolower($in->user), false);

        return new TasksPayloadOutput([]);
    }
}
