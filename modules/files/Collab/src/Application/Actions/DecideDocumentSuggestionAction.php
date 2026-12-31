<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\DecideDocumentSuggestionInput;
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
