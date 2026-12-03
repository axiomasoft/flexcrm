<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use FlexCrm\Modules\Tasks\Application\Dependency\Services\TaskDependencyService;
use FlexCrm\Modules\Tasks\Application\Dtos\GetTaskRecurrenceInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Recurrence\Services\RecurrenceRuleService;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.recurrence.get', mutation: false, summary: 'Get a task recurrence rule by ID')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/recurrence/{id}')]
#[RequiresPermission('tsk.task.view')]
#[RequiresEntitlement(featureKey: TaskDependencyService::FEATURE)]
final readonly class GetTaskRecurrenceQuery
{
    public function __construct(private RecurrenceRuleService $rules) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] GetTaskRecurrenceInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        return new TasksPayloadOutput($this->rules->read(strtolower($in->id)));
    }
}
