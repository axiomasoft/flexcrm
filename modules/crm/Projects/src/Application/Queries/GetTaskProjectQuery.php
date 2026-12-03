<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Queries;

use FlexCrm\Modules\Projects\Application\Dtos\GetProjectInput as LegacyGetProjectInput;
use FlexCrm\Modules\Projects\Application\Dtos\ProjectsPayloadOutput;
use FlexCrm\Modules\Tasks\Contracts\ProjectRecords;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetTaskProjectQuery
{
    public function __construct(private ProjectRecords $projects) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] LegacyGetProjectInput $in, OperationContext $ctx): ProjectsPayloadOutput
    {
        return new ProjectsPayloadOutput($this->projects->readProject(strtolower($in->id)));
    }
}
