<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\TaskParticipantInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\SetTaskWatcherAction;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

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
