<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use FlexCrm\Modules\Tasks\Application\Dtos\ListTasksInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\ListTasksAction;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.task.list', mutation: false, summary: 'List tasks visible to the current actor')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/tasks')]
#[ExposeMcp(name: 'tasks_search_tasks', description: 'Search and paginate visible CRM tasks.', readOnlyHint: true)]
#[RequiresPermission('tsk.task.view')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class ListTasksQuery
{
    public function __construct(private ListTasksAction $action) {}

    #[\NoDiscard]
    public function execute(ListTasksInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        if ($in->after !== null && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $in->after) !== 1) {
            throw TaskRuleViolation::invalidInput('Invalid task input.', 'validation_failed');
        }

        return new TasksPayloadOutput($this->action->execute($in->after === null ? null : strtolower($in->after)));
    }
}
