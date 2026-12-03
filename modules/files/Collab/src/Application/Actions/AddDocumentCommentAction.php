<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexCrm\Modules\Collab\Application\Dtos\AddDocumentCommentInput;
use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Review\ReviewGateway;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(id: 'collab.comments.store', mutation: true, idempotency: IdempotencyPolicy::REQUIRED_JCS_24H, summary: 'Add an anchored review comment to a document')]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/docs/{id}/comments', successStatus: 201)]
#[ExposeMcp(name: 'office_add_document_comment', description: 'Add an anchored review comment to an office document.')]
#[RequiresPermission('files.document.comment')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled')]
final readonly class AddDocumentCommentAction
{
    public function __construct(
        private ReviewGateway $review,
        private ?CollabExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] AddDocumentCommentInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        $key = $ctx->idempotencyKey ?? $in->idempotencyKey;
        if (!is_string($key) || preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $key) !== 1
            || $in->body === '' || mb_strlen($in->body) > 8192) {
            throw CollabProblems::validation('Invalid comment input.');
        }

        $anchorData = $in->anchor;
        $expectedKeys = ['generation', 'source_position', 'schema_version', 'block_id', 'selector_kind', 'selector_payload', 'quote_text'];
        if (array_diff_key($anchorData, array_flip($expectedKeys)) !== []
            || !is_int($anchorData['generation'] ?? null) || $anchorData['generation'] < 0
            || !is_int($anchorData['source_position'] ?? null) || $anchorData['source_position'] < 0
            || !is_int($anchorData['schema_version'] ?? null) || $anchorData['schema_version'] < 1 || $anchorData['schema_version'] > 2147483647
            || !is_string($anchorData['block_id'] ?? null) || $anchorData['block_id'] === '' || mb_strlen($anchorData['block_id']) > 255
            || !is_string($anchorData['selector_kind'] ?? null)
            || !is_array($anchorData['selector_payload'] ?? null)
            || (($anchorData['quote_text'] ?? null) !== null && (!is_string($anchorData['quote_text']) || mb_strlen($anchorData['quote_text']) > 4096))) {
            throw CollabProblems::validation('Invalid comment anchor.');
        }

        $exec = $this->executionScope ?? throw CollabProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.');
        $created = $this->review->addComment($exec->scope, $exec->actor, $in->id, $key, $in->body, $anchorData);

        return new CollabPayloadOutput(
            payload: ['data' => $created['data']],
            statusCode: 201,
            headers: ['ETag' => $created['etag']],
        );
    }
}
