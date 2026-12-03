<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\IssueCollaborationTokenInput;
use FlexCrm\Modules\Collab\Application\Token\Actions\IssueCollaborationTokenAction as LegacyIssueCollaborationTokenAction;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'collab.session.issue_token', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Issue a document collaboration room session token')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/docs/{id}/collab-token', successStatus: 201)]
#[RequiresPermission('files.document.read')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class IssueCollaborationTokenAction
{
    public function __construct(
        private LegacyIssueCollaborationTokenAction $issue,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] IssueCollaborationTokenInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        $exec = $this->executionScope ?? throw new DomainProblem(ProblemCategory::Authorization, 'files_scope_required', 'Files request scope is required.', httpStatusOverride: 403);

        return new CollabPayloadOutput(
            payload: $this->issue->execute($exec->scope, $exec->actor, $in->id)->toArray(),
            statusCode: 201,
            headers: ['Cache-Control' => 'no-store'],
        );
    }
}
