<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Application\Dtos\ListProjectsInput;
use FlexCrm\Modules\Projects\Application\Dtos\ProjectsPayloadOutput;
use FlexCrm\Modules\Tasks\Contracts\ProjectRecords;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'projects.project.list', mutation: false, summary: 'List projects visible to the actor')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/tasks/projects')]
#[RequiresPermission('tsk.project.manage')]
#[RequiresEntitlement(featureKey: 'tasks.processes.enabled')]
final readonly class ListProjectsQuery
{
    public function __construct(private ProjectRecords $projects) {}

    #[\NoDiscard]
    public function execute(ListProjectsInput $in, OperationContext $ctx): ProjectsPayloadOutput
    {
        if ($in->after !== null && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $in->after) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'protocol.validation_failed', 'Invalid task input.', httpStatusOverride: 422);
        }

        return new ProjectsPayloadOutput($this->projects->pageProjects($in->after === null ? null : strtolower($in->after)));
    }
}
