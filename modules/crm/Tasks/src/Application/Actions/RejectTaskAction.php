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

#[Operation(id: 'tasks.task.reject', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, hitl: HitlPolicy::OPTIONAL_ELICITATION, summary: 'Reject a submitted task back to in progress')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/{id}/reject')]
#[ExposeMcp(name: 'tasks_reject_task', description: 'Reject a submitted task with a required reason.', destructiveHint: true)]
#[RequiresPermission('tsk.task.accept')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class RejectTaskAction
{
    public function __construct(private RecordTaskResultAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] TransitionTaskInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        return $this->action->execute($in->resultInput(), TaskTransition::Reject, $ctx);
    }
}
