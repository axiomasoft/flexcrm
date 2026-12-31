<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Dtos\TransitionTaskInput;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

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
