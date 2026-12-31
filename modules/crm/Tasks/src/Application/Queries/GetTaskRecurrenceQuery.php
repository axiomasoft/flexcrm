<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use FlexCrm\Modules\Tasks\Application\Dtos\GetTaskRecurrenceInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Recurrence\Services\RecurrenceRuleService;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.recurrence.get', mutation: false, summary: 'Get a task recurrence rule by ID')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/recurrence/{id}')]
#[RequiresPermission('tsk.task.view')]
#[RequiresEntitlement(featureKey: 'tasks.recurrence_dependencies_kpi.enabled')]
final readonly class GetTaskRecurrenceQuery
{
    public function __construct(private RecurrenceRuleService $rules) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] GetTaskRecurrenceInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        return new TasksPayloadOutput($this->rules->read(strtolower($in->id)));
    }
}
