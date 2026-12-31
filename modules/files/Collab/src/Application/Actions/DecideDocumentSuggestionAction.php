<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\DecideDocumentSuggestionInput;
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

#[Operation(id: 'collab.suggestions.decide', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Accept or reject a tracked edit suggestion')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/docs/{id}/suggestions/{suggestion}/accept')]
#[RequiresPermission('files.document.edit')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class DecideDocumentSuggestionAction
{
    private const string LOWER_UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    public function __construct(
        private ReviewGateway $review,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] DecideDocumentSuggestionInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        if ($in->generation < 0
            || $in->version < 1 || $in->version > 2147483647
            || preg_match(self::LOWER_UUID, $in->commandId) !== 1) {
            throw CollabProblems::validation('Invalid suggestion decision input.');
        }

        $exec = $this->executionScope ?? throw CollabProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.');
        $accept = $in->accept ?? ($exec->routeName === 'files.editor-pro.suggestions.accept');
        $decision = $this->review->decideSuggestion(
            $exec->scope,
            $exec->actor,
            $in->id,
            $in->suggestion,
            $in->generation,
            $in->version,
            $in->commandId,
            $accept,
        );

        return new CollabPayloadOutput(
            payload: ['data' => $decision['data']],
            statusCode: $decision['status'],
            headers: ['ETag' => $decision['etag']],
        );
    }
}
