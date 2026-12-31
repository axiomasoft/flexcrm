<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Queries;

use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\ListRevisionPinsInput;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Review\ReviewGateway;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromQuery;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(id: 'collab.pins.index', mutation: false, summary: 'List pinned revisions for a document')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/docs/{id}/revision-pins')]
#[RequiresPermission('files.document.read')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class ListRevisionPinsQuery
{
    public function __construct(
        private ReviewGateway $review,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] #[FromQuery] ListRevisionPinsInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        if ($in->limit < 1 || $in->limit > 100 || ($in->cursor !== null && strlen($in->cursor) > 2048)) {
            throw CollabProblems::validation('Invalid pagination parameters.');
        }
        $exec = $this->executionScope ?? throw CollabProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.');

        return new CollabPayloadOutput($this->review->pagePins($exec->scope, $exec->actor, $in->id, $in->limit, $in->cursor));
    }
}
