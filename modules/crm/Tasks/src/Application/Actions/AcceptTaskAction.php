<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Dtos\TransitionTaskInput;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.task.accept', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, hitl: HitlPolicy::OPTIONAL_ELICITATION, summary: 'Accept a submitted task')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/{id}/accept')]
#[ExposeMcp(name: 'tasks_accept_task', description: 'Accept and complete a submitted task.', destructiveHint: true)]
#[RequiresPermission('tsk.task.accept')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class AcceptTaskAction
{
    public function __construct(private RecordTaskResultAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] TransitionTaskInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        return $this->action->execute($in->resultInput(), TaskTransition::Accept, $ctx);
    }
}
