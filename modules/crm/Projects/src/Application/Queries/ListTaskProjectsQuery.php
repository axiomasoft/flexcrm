<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Projects\Application\Dtos\ListProjectsInput as LegacyListProjectsInput;
use FlexCrm\Modules\Projects\Application\Dtos\ProjectsPayloadOutput;
use FlexCrm\Modules\Tasks\Contracts\ProjectRecords;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListTaskProjectsQuery
{
    public function __construct(private ProjectRecords $projects) {}

    #[\NoDiscard]
    public function execute(LegacyListProjectsInput $in, OperationContext $ctx): ProjectsPayloadOutput
    {
        if ($in->after !== null && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $in->after) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'protocol.validation_failed', 'Invalid task input.', httpStatusOverride: 422);
        }

        return new ProjectsPayloadOutput($this->projects->pageProjects($in->after === null ? null : strtolower($in->after)));
    }
}
