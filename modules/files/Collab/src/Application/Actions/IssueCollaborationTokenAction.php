<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\IssueCollaborationTokenInput;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Token\CollaborationTokenIssuer;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'collab.session.issue_token', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Issue a document collaboration room session token')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/docs/{id}/collab-token', successStatus: 201)]
#[RequiresPermission('files.document.read')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class IssueCollaborationTokenAction
{
    public function __construct(
        private CollaborationTokenIssuer $issuer,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] IssueCollaborationTokenInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        $exec = $this->executionScope ?? throw CollabProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.');

        return new CollabPayloadOutput(
            payload: $this->issuer->issue($exec->scope, $exec->actor, $in->id),
            statusCode: 201,
            headers: ['Cache-Control' => 'no-store'],
        );
    }
}
