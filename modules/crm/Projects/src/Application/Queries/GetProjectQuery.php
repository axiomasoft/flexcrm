<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Queries;

use FlexCrm\Modules\Projects\Application\Dtos\GetProjectInput;
use FlexCrm\Modules\Projects\Application\Dtos\ProjectsPayloadOutput;
use FlexCrm\Modules\Tasks\Contracts\ProjectRecords;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'projects.project.get', mutation: false, summary: 'Get project details by ID')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/projects/{id}')]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class GetProjectQuery
{
    public function __construct(private ProjectRecords $projects) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] GetProjectInput $in, OperationContext $ctx): ProjectsPayloadOutput
    {
        return new ProjectsPayloadOutput($this->projects->readProject(strtolower($in->id)));
    }
}
