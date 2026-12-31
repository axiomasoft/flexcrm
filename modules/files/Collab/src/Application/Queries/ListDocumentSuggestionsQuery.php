<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Queries;

use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\ListDocumentSuggestionsInput;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Review\ReviewGateway;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromQuery;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

#[Operation(id: 'collab.suggestions.index', mutation: false, summary: 'List tracked change suggestions for a document')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/docs/{id}/suggestions')]
#[RequiresPermission('files.document.read')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class ListDocumentSuggestionsQuery
{
    public function __construct(
        private ReviewGateway $review,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] #[FromQuery] ListDocumentSuggestionsInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        if ($in->limit < 1 || $in->limit > 100 || ($in->cursor !== null && strlen($in->cursor) > 2048)) {
            throw CollabProblems::validation('Invalid pagination parameters.');
        }
        $exec = $this->executionScope ?? throw CollabProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.');

        return new CollabPayloadOutput($this->review->pageSuggestions($exec->scope, $exec->actor, $in->id, $in->limit, $in->cursor));
    }
}
