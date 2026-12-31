<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\PinDocumentRevisionInput;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Review\ReviewGateway;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

#[Operation(id: 'collab.pins.store', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Pin a document revision to protect it from pruning')]
#[ExposeRest(method: HttpMethod::PUT, path: '/api/v1/docs/{id}/revision-pins/{revision}', successStatus: 201)]
#[RequiresPermission('files.document.edit')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class PinDocumentRevisionAction
{
    public function __construct(
        private ReviewGateway $review,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] PinDocumentRevisionInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        $exec = $this->executionScope ?? throw CollabProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.');
        $pin = $this->review->pinRevision($exec->scope, $exec->actor, $in->id, $in->revision);

        return new CollabPayloadOutput(
            payload: ['data' => $pin],
            statusCode: 201,
        );
    }
}
