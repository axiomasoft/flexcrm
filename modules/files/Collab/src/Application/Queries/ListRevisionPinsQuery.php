<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\CollabResourceFormatter;
use FlexCrm\Modules\Collab\Application\Dtos\ListRevisionPinsInput;
use FlexCrm\Modules\Collab\Domain\Review\ReviewPins;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\EditorPro\Review\Data\RevisionPinData;

#[Operation(id: 'collab.pins.index', mutation: false, summary: 'List pinned revisions for a document')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/docs/{id}/revision-pins')]
#[RequiresPermission('files.document.read')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class ListRevisionPinsQuery
{
    public function __construct(
        private ReviewPins $pins,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] #[FromQuery] ListRevisionPinsInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        if ($in->limit < 1 || $in->limit > 100 || ($in->cursor !== null && strlen($in->cursor) > 2048)) {
            throw new DomainProblem(ProblemCategory::Validation, 'validation_failed', 'Invalid pagination parameters.', httpStatusOverride: 422);
        }
        $exec = $this->executionScope ?? throw new DomainProblem(ProblemCategory::Authorization, 'files_scope_required', 'Files request scope is required.', httpStatusOverride: 403);
        $page = $this->pins->page($exec->scope, $exec->actor, $in->id, new ListOptions($in->limit, $in->cursor));

        return new CollabPayloadOutput([
            'data' => array_map(static fn (RevisionPinData $item): array => CollabResourceFormatter::pin($item), $page->items),
            'next_cursor' => $page->nextCursor,
        ]);
    }
}
