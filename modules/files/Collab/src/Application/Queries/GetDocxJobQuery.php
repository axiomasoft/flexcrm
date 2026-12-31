<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Queries;

use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\CollabResourceFormatter;
use FlexCrm\Modules\Collab\Application\Dtos\GetDocxJobInput;
use FlexCrm\Modules\Collab\Domain\Exchange\DocxExchangeDispatcher;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'collab.docx.status', mutation: false, summary: 'Get DOCX exchange job status')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/docs/{id}/docx/jobs/{job}')]
#[RequiresPermission('files.document.read')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class GetDocxJobQuery
{
    public function __construct(
        private DocxExchangeDispatcher $dispatcher,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] GetDocxJobInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        $exec = $this->executionScope ?? throw CollabProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.');
        $entry = $this->dispatcher->status($exec->scope, $exec->actor, $in->id, $in->job);

        return new CollabPayloadOutput(
            payload: ['data' => CollabResourceFormatter::docxJob($entry)],
            headers: ['Cache-Control' => 'no-store'],
        );
    }
}
