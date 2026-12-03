<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use FlexCrm\Modules\Tasks\Application\Dtos\GetTaskKpiPerformanceInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TasksPayloadOutput;
use FlexCrm\Modules\Tasks\Application\Kpi\Actions\ReadTaskPerformanceAction;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'tasks.kpi.performance', mutation: false, summary: 'Read daily task KPI performance series')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/kpi/performance')]
#[RequiresPermission('tsk.task.view')]
#[RequiresEntitlement(featureKey: 'tasks.recurrence_dependencies_kpi.enabled')]
final readonly class GetTaskKpiPerformanceQuery
{
    public function __construct(private ReadTaskPerformanceAction $action) {}

    #[\NoDiscard]
    public function execute(GetTaskKpiPerformanceInput $in, OperationContext $ctx): TasksPayloadOutput
    {
        return new TasksPayloadOutput($this->action->execute($in->from, $in->through));
    }
}
