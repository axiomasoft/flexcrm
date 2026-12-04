<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use Closure;
use FlexCrm\Modules\Collab\Application\Dtos\AddDocumentCommentInput;
use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Review\ReviewGateway;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * `collab.comments.add` / MCP `office_add_comment` — adds an anchored review comment
 * using `target_block_id` and `quoted_text` via `RelativePosition`.
 */
#[Operation(
    id: 'collab.comments.store',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Add an anchored review comment to a document',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/docs/{id}/comments', successStatus: 201)]
#[ExposeWire(
    path: '/internal/v1/collab/comments/add',
    allowedCallers: ['files', 'ai'],
    mutation: true,
)]
#[ExposeMcp(
    name: 'office_add_comment',
    description: 'Add an anchored review comment referencing target_block_id and quoted_text via RelativePosition.',
)]
#[RequiresPermission('files.document.comment')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled', appSlot: 'addon:collab')]
final readonly class AddDocumentCommentAction
{
    /**
     * @param ?Closure(array<string, mixed>): array<string, mixed> $commentWriter
     */
    public function __construct(
        private ?ReviewGateway $review = null,
        private ?CollabExecutionScope $executionScope = null,
        private ?Closure $commentWriter = null,
    ) {}

    #[\NoDiscard]
    public function execute(
        #[FromRoute] AddDocumentCommentInput|AddMcpDocumentCommentInput $in,
        OperationContext $ctx,
    ): CollabPayloadOutput {
        if ($in instanceof AddMcpDocumentCommentInput) {
            return $this->addAnchoredMcpComment($in, $ctx);
        }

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
        $review = $this->review ?? throw CollabProblems::fromCode('review_gateway_unavailable', 503, retryable: true);
        $created = $review->addComment($exec->scope, $exec->actor, $in->id, $key, $in->body, $anchorData);

        return new CollabPayloadOutput(
            payload: ['data' => $created['data']],
            statusCode: 201,
            headers: ['ETag' => $created['etag']],
        );
    }

    private function addAnchoredMcpComment(AddMcpDocumentCommentInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        if (! PermissionScope::isUuid($in->nodeId)
            || $in->targetBlockId === '' || mb_strlen($in->targetBlockId) > 255
            || $in->quotedText === '' || mb_strlen($in->quotedText) > 4096
            || $in->body === '' || mb_strlen($in->body) > 8192
            || $in->relativePosition === '') {
            throw CollabProblems::validation('Invalid MCP anchored comment payload.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw CollabProblems::fromCode('scope_required', 403);
        $comment = [
            'account_id' => $ctx->accountId->value,
            'company_id' => $companyId,
            'node_id' => strtolower($in->nodeId),
            'target_block_id' => $in->targetBlockId,
            'quoted_text' => $in->quotedText,
            'relative_position' => $in->relativePosition,
            'body' => $in->body,
            'anchor_status' => 'active',
            'outbox_event' => 'collab.comment.added.v1',
        ];

        $saved = $this->commentWriter !== null ? ($this->commentWriter)($comment) : $comment;

        return new CollabPayloadOutput(
            payload: ['data' => $saved],
            statusCode: 201,
        );
    }
}

final readonly class AddMcpDocumentCommentInput
{
    public function __construct(
        public string $nodeId,
        public string $targetBlockId,
        public string $quotedText,
        public string $body,
        public string $relativePosition,
    ) {}
}
