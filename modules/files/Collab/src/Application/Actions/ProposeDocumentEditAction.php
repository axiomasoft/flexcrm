<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use Closure;
use FlexCrm\Modules\Collab\Application\Dtos\CollabExecutionScope;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Application\Dtos\ProposeDocumentEditInput;
use FlexCrm\Modules\Collab\Application\Queries\GetDocumentReadSnapshotQuery;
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
 * `collab.documents.propose_edit` / MCP `office_propose_document_edit` — verifies AEAD `read_token`
 * and stores an out-of-band suggestion in `files.v_document_suggestions` using `Y.encodeRelativePosition`
 * (`yjs_anchor_start`, `yjs_anchor_end`) without mutating live `Y.Doc`.
 */
#[Operation(
    id: 'collab.suggestions.store',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Propose a tracked edit suggestion on a document without mutating live Y.Doc',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/docs/{id}/suggestions', successStatus: 201)]
#[ExposeWire(
    path: '/internal/v1/collab/documents/propose-edit',
    allowedCallers: ['files', 'ai'],
    mutation: true,
)]
#[ExposeMcp(
    name: 'office_propose_document_edit',
    description: 'Draft an unapplied edit proposal in files.v_document_suggestions with Y.encodeRelativePosition anchors without mutating live Y.Doc.',
)]
#[RequiresPermission('files.document.suggest')]
#[RequiresEntitlement(featureKey: 'files.collab.enabled', appSlot: 'addon:collab')]
final readonly class ProposeDocumentEditAction
{
    private const string LOWER_UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const array KINDS = ['text', 'mark_change', 'attr_change', 'block_split', 'block_join', 'list_change', 'table_change'];

    /**
     * @param ?Closure(array<string, mixed>): array<string, mixed> $suggestionWriter
     * @param ?Closure(): int $clockSeconds
     */
    public function __construct(
        private ?ReviewGateway $review = null,
        private ?CollabExecutionScope $executionScope = null,
        private ?Closure $suggestionWriter = null,
        private string $aeadKey = '',
        private ?Closure $clockSeconds = null,
    ) {}

    #[\NoDiscard]
    public function execute(
        #[FromRoute('id', 'documentId')] ProposeDocumentEditInput|ProposeMcpDocumentEditInput $in,
        OperationContext $ctx,
    ): CollabPayloadOutput {
        if ($in instanceof ProposeMcpDocumentEditInput) {
            return $this->proposeWithRelativePosition($in, $ctx);
        }

        if (
            preg_match(self::LOWER_UUID, $in->id) !== 1
            || ($in->groupId !== null && preg_match(self::LOWER_UUID, $in->groupId) !== 1)
            || $in->generation < 0
            || $in->basePosition < 0
            || $in->schemaVersion < 1 || $in->schemaVersion > 2147483647
            || !in_array($in->kind, self::KINDS, true)
            || $in->blockId === '' || mb_strlen($in->blockId) > 255
            || ($in->kind === 'text' && ($in->fromUtf16 === null || $in->fromUtf16 < 0 || $in->toUtf16 === null || $in->toUtf16 < 0))
            || ($in->before !== null && mb_strlen($in->before) > 16384)
            || ($in->after !== null && mb_strlen($in->after) > 16384)
            || count($in->selector) > 32
            || count($in->payload) > 32
        ) {
            throw CollabProblems::validation('Invalid suggestion payload.');
        }

        $exec = $this->executionScope ?? throw CollabProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.');
        $review = $this->review ?? throw CollabProblems::fromCode('review_gateway_unavailable', 503, retryable: true);
        $data = array_filter([
            'id' => $in->id,
            'group_id' => $in->groupId,
            'generation' => $in->generation,
            'base_position' => $in->basePosition,
            'schema_version' => $in->schemaVersion,
            'kind' => $in->kind,
            'block_id' => $in->blockId,
            'from_utf16' => $in->fromUtf16,
            'to_utf16' => $in->toUtf16,
            'before' => $in->before,
            'after' => $in->after,
            'selector' => $in->selector,
            'payload' => $in->payload,
        ], static fn (mixed $v): bool => $v !== null);

        $proposal = $review->proposeSuggestion($exec->scope, $exec->actor, $in->documentId, $data);

        return new CollabPayloadOutput(
            payload: ['data' => $proposal['data']],
            statusCode: 201,
            headers: ['ETag' => $proposal['etag']],
        );
    }

    private function proposeWithRelativePosition(ProposeMcpDocumentEditInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        if (! PermissionScope::isUuid($in->nodeId)
            || $in->targetBlockId === '' || mb_strlen($in->targetBlockId) > 255
            || mb_strlen($in->expected) > 16384
            || mb_strlen($in->replacement) > 16384
            || $in->yjsAnchorStart === ''
            || $in->yjsAnchorEnd === '') {
            throw CollabProblems::validation('Invalid suggestion proposal with Y.encodeRelativePosition anchors.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw CollabProblems::fromCode('scope_required', 403);
        $now = $this->clockSeconds !== null ? ($this->clockSeconds)() : time();
        $claims = GetDocumentReadSnapshotQuery::verifyReadToken(
            $in->readToken,
            $this->aeadKey,
            $ctx,
            strtolower($in->nodeId),
            $now,
        );

        $proposalId = $in->proposalId ?? $ctx->operationId->value;
        $record = [
            'proposal_id' => strtolower($proposalId),
            'account_id' => $ctx->accountId->value,
            'company_id' => $companyId,
            'node_id' => strtolower($in->nodeId),
            'revision_id' => $claims['rev'],
            'target_block_id' => $in->targetBlockId,
            'expected' => $in->expected,
            'replacement' => $in->replacement,
            'yjs_anchor_start' => $in->yjsAnchorStart,
            'yjs_anchor_end' => $in->yjsAnchorEnd,
            'y_doc_mutated' => false,
            'status' => 'open',
            'outbox_event' => 'collab.suggestion.proposed.v1',
        ];

        $saved = $this->suggestionWriter !== null ? ($this->suggestionWriter)($record) : $record;

        return new CollabPayloadOutput(
            payload: ['data' => $saved],
            statusCode: 201,
        );
    }
}

final readonly class ProposeMcpDocumentEditInput
{
    public function __construct(
        public string $nodeId,
        public string $readToken,
        public string $targetBlockId,
        public string $expected,
        public string $replacement,
        public string $yjsAnchorStart,
        public string $yjsAnchorEnd,
        public ?string $proposalId = null,
    ) {}
}
