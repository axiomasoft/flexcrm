<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\UnpinDocumentRevisionInput;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Review\ReviewGateway;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'collab.pins.destroy', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Unpin a previously pinned document revision')]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/docs/{id}/revision-pins/{revision}', successStatus: 204)]
#[RequiresPermission('files.document.edit')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class UnpinDocumentRevisionAction
{
    public function __construct(
        private ReviewGateway $review,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] UnpinDocumentRevisionInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        $exec = $this->executionScope ?? throw CollabProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.');
        $this->review->unpinRevision($exec->scope, $exec->actor, $in->id, $in->revision);

        return new CollabPayloadOutput(statusCode: 204);
    }
}
