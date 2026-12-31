<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\RemoveTaskParticipantInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\RemoveCoassigneeAction;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.participant.remove_coassignee', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Remove a coassignee from a task')]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/tasks/{id}/coassignees/{user}', successStatus: 204)]
#[RequiresPermission('tsk.task.edit')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class RemoveTaskCoassigneeAction
{
    public function __construct(private RemoveCoassigneeAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] RemoveTaskParticipantInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        $this->action->execute(strtolower($in->id), strtolower($in->user));

        return new TasksPayloadOutput([]);
    }
}
