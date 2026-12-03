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

#[Operation(id: 'tasks.task.submit', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, hitl: HitlPolicy::OPTIONAL_ELICITATION, summary: 'Submit a task for review')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/{id}/submit')]
#[ExposeMcp(name: 'tasks_submit_task', description: 'Submit an in-progress task for acceptance review.', destructiveHint: true)]
#[RequiresPermission('tsk.task.submit')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class SubmitTaskAction
{
    public function __construct(private TransitionTaskAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] TransitionTaskInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        return new TasksPayloadOutput($this->action->execute(strtolower($in->id), TaskTransition::Submit, null, $in->version));
    }
}
