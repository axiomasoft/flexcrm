<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Dtos\TransitionTaskInput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\TransitionTaskAction;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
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

#[Operation(id: 'tasks.task.reject', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, hitl: HitlPolicy::OPTIONAL_ELICITATION, summary: 'Reject a submitted task back to in progress')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/{id}/reject')]
#[ExposeMcp(name: 'tasks_reject_task', description: 'Reject a submitted task with a required reason.', destructiveHint: true)]
#[RequiresPermission('tsk.task.accept')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class RejectTaskAction
{
    public function __construct(private TransitionTaskAction $action) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] TransitionTaskInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        if ($in->rejectReason === null || trim($in->rejectReason) === '' || mb_strlen($in->rejectReason) > 2000) {
            throw TaskRuleViolation::invalidInput('Invalid task input.', 'validation_failed');
        }

        return new TasksPayloadOutput(
            $this->action->execute(strtolower($in->id), TaskTransition::Reject, $in->rejectReason, $in->version),
        );
    }
}
