<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Tasks\Application\Dependency\Services\TaskDependencyService;
use FlexCrm\Modules\Tasks\Application\Dtos\DeleteTaskRecurrenceInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningInputMapper;
use FlexCrm\Modules\Tasks\Application\Recurrence\Services\RecurrenceRuleService;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.recurrence.delete', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Archive a task recurrence rule')]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/tasks/recurrence/{id}', successStatus: 204)]
#[RequiresPermission('tsk.task.edit')]
#[RequiresEntitlement(featureKey: TaskDependencyService::FEATURE)]
final readonly class DeleteTaskRecurrenceAction
{
    public function __construct(private RecurrenceRuleService $rules) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] DeleteTaskRecurrenceInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        if ($in->ruleVersion < 1) {
            throw PlanningInputMapper::invalid();
        }
        $this->rules->update(strtolower($in->id), $in->ruleVersion, ['status' => 'archived']);

        return new TasksPayloadOutput([]);
    }
}
