<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Queries;

use FlexCrm\Modules\Projects\Application\Dtos\GetProjectInput as LegacyGetProjectInput;
use FlexCrm\Modules\Projects\Application\Dtos\ProjectsPayloadOutput;
use FlexCrm\Modules\Projects\Application\Actions\ProjectWorkspaceAction;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetTaskProjectQuery
{
    public function __construct(private ProjectWorkspaceAction $projects) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] LegacyGetProjectInput $in, OperationContext $ctx): ProjectsPayloadOutput
    {
        return new ProjectsPayloadOutput($this->projects->execute(new \FlexCrm\Modules\Projects\Application\Dtos\ProjectWorkspaceInput(strtolower($in->id)), $ctx));
    }
}
