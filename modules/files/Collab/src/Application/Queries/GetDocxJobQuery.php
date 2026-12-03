<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\CollabResourceFormatter;
use FlexCrm\Modules\Collab\Application\Dtos\GetDocxJobInput;
use FlexCrm\Modules\Collab\Domain\Exchange\DocxExchangeJobs;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'collab.docx.status', mutation: false, summary: 'Get DOCX exchange job status')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/docs/{id}/docx/jobs/{job}')]
#[RequiresPermission('files.document.read')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class GetDocxJobQuery
{
    public function __construct(
        private DocxExchangeJobs $jobs,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] GetDocxJobInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        $exec = $this->executionScope ?? throw new DomainProblem(ProblemCategory::Authorization, 'files_scope_required', 'Files request scope is required.', httpStatusOverride: 403);
        $entry = $this->jobs->status($exec->scope, $exec->actor, $in->id, $in->job);

        return new CollabPayloadOutput(
            payload: ['data' => CollabResourceFormatter::docxJob($entry)],
            headers: ['Cache-Control' => 'no-store'],
        );
    }
}
