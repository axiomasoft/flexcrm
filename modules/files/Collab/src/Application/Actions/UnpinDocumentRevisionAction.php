<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\UnpinDocumentRevisionInput;
use FlexCrm\Modules\Collab\Domain\Review\ReviewPins;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'collab.pins.destroy', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Unpin a previously pinned document revision')]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/docs/{id}/revision-pins/{revision}', successStatus: 204)]
#[RequiresPermission('files.document.edit')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class UnpinDocumentRevisionAction
{
    public function __construct(
        private ReviewPins $pins,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] UnpinDocumentRevisionInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        $exec = $this->executionScope ?? throw new DomainProblem(ProblemCategory::Authorization, 'files_scope_required', 'Files request scope is required.', httpStatusOverride: 403);
        $this->pins->unpin($exec->scope, $exec->actor, $in->id, $in->revision);

        return new CollabPayloadOutput(statusCode: 204);
    }
}
