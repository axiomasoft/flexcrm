<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Dtos\TransitionTaskInput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\TransitionTaskAction;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.task.accept', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, hitl: HitlPolicy::OPTIONAL_ELICITATION, summary: 'Accept a submitted task')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/{id}/accept')]
#[ExposeMcp(name: 'tasks_accept_task', description: 'Accept and complete a submitted task.', destructiveHint: true)]
#[RequiresPermission('tsk.task.accept')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class AcceptTaskAction
{
    public function __construct(private TransitionTaskAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] TransitionTaskInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        return new TasksPayloadOutput($this->action->execute(strtolower($in->id), TaskTransition::Accept, null, $in->version));
    }
}
