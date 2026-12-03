<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\CollabResourceFormatter;
use FlexCrm\Modules\Collab\Application\Dtos\PinDocumentRevisionInput;
use FlexCrm\Modules\Collab\Domain\Review\ReviewPins;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'collab.pins.store', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Pin a document revision to protect it from pruning')]
#[ExposeRest(method: HttpMethod::PUT, path: '/api/v1/docs/{id}/revision-pins/{revision}', successStatus: 201)]
#[RequiresPermission('files.document.edit')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class PinDocumentRevisionAction
{
    public function __construct(
        private ReviewPins $pins,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] PinDocumentRevisionInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        $exec = $this->executionScope ?? throw new DomainProblem(ProblemCategory::Authorization, 'files_scope_required', 'Files request scope is required.', httpStatusOverride: 403);
        $pin = $this->pins->pin($exec->scope, $exec->actor, $in->id, $in->revision);

        return new CollabPayloadOutput(
            payload: ['data' => CollabResourceFormatter::pin($pin)],
            statusCode: 201,
        );
    }
}
