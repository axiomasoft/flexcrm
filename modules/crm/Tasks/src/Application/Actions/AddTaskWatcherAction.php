<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\TaskParticipantInput;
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

#[Operation(id: 'tasks.participant.add_watcher', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Add a watcher to a task')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/{id}/watchers', successStatus: 201)]
#[RequiresPermission('tsk.task.edit')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class AddTaskWatcherAction
{
    public function __construct(private SetTaskWatcherAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] TaskParticipantInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $userId = strtolower($in->userId);
        $this->action->execute(strtolower($in->id), $userId, true);

        return new TasksPayloadOutput(['user_id' => $userId]);
    }
}
