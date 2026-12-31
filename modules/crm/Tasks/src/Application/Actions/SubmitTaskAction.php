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

#[Operation(id: 'tasks.task.submit', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, hitl: HitlPolicy::OPTIONAL_ELICITATION, summary: 'Submit a task for review')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/{id}/submit')]
#[ExposeMcp(name: 'tasks_submit_task', description: 'Submit an in-progress task for acceptance review.', destructiveHint: true)]
#[RequiresPermission('tsk.task.submit')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class SubmitTaskAction
{
    public function __construct(private RecordTaskResultAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] TransitionTaskInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        return $this->action->execute($in->resultInput(), TaskTransition::Submit, $ctx);
    }
}
