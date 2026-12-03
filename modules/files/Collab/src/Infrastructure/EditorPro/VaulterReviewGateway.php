<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\EditorPro;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Collab\Application\Review\Actions\CreateAnchoredCommentAction;
use FlexCrm\Modules\Collab\Application\Review\Actions\ProposeSuggestionAction;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Review\ReviewComments;
use FlexCrm\Modules\Collab\Domain\Review\ReviewGateway;
use FlexCrm\Modules\Collab\Domain\Review\ReviewPins;
use FlexCrm\Modules\Collab\Domain\Review\ReviewSuggestions;
use Illuminate\Contracts\Auth\Access\Authorizable;
use InvalidArgumentException;
use Vaulter\Drive\Data\ListOptions;
use Vaulter\EditorPro\Review\Data\AnchoredCommentData;
use Vaulter\EditorPro\Review\Data\CommentAnchorInput;
use Vaulter\EditorPro\Review\Data\RevisionPinData;
use Vaulter\EditorPro\Review\Data\TextSuggestion;
use Vaulter\EditorPro\Review\Enums\SelectorKind;

final readonly class VaulterReviewGateway implements ReviewGateway
{
    public function __construct(
        private ReviewComments $comments,
        private CreateAnchoredCommentAction $createComment,
        private ReviewSuggestions $suggestions,
        private ProposeSuggestionAction $proposeSuggestion,
        private ReviewPins $pins,
    ) {}

    public function pageComments(ScopeContext $scope, object $actor, string $nodeId, int $limit, ?string $cursor): array
    {
        $page = $this->comments->page($scope, self::authorizable($actor), $nodeId, new ListOptions($limit, $cursor));

        return [
            'data' => array_map(self::formatComment(...), $page->items),
            'next_cursor' => $page->nextCursor,
        ];
    }

    public function addComment(ScopeContext $scope, object $actor, string $nodeId, string $idempotencyKey, string $body, array $anchorData): array
    {
        $selectorKind = SelectorKind::tryFrom((string) ($anchorData['selector_kind'] ?? ''))
            ?? throw CollabProblems::validation('Invalid selector kind.');

        $anchor = new CommentAnchorInput(
            $anchorData['generation'],
            $anchorData['source_position'],
            $anchorData['schema_version'],
            $anchorData['block_id'],
            $selectorKind,
            $anchorData['selector_payload'],
            $anchorData['quote_text'] ?? '',
        );

        $comment = $this->createComment->execute($scope, self::authorizable($actor), $nodeId, $idempotencyKey, $body, $anchor);

        return [
            'data' => self::formatComment($comment),
            'etag' => $comment->etag,
        ];
    }

    public function setCommentArchived(ScopeContext $scope, object $actor, string $nodeId, string $commentId, int $version, bool $archived): array
    {
        return self::formatComment($this->comments->setArchived($scope, self::authorizable($actor), $nodeId, $commentId, $version, $archived));
    }

    public function setCommentResolved(ScopeContext $scope, object $actor, string $nodeId, string $commentId, int $version, bool $resolved): array
    {
        return self::formatComment($this->comments->setResolved($scope, self::authorizable($actor), $nodeId, $commentId, $version, $resolved));
    }

    public function pageSuggestions(ScopeContext $scope, object $actor, string $nodeId, int $limit, ?string $cursor): array
    {
        $page = $this->suggestions->page($scope, self::authorizable($actor), $nodeId, new ListOptions($limit, $cursor));

        return [
            'data' => array_map(self::formatSuggestion(...), $page->items),
            'next_cursor' => $page->nextCursor,
        ];
    }

    public function proposeSuggestion(ScopeContext $scope, object $actor, string $documentId, array $data): array
    {
        try {
            $proposal = $this->proposeSuggestion->execute($scope, self::authorizable($actor), $documentId, $data);
        } catch (InvalidArgumentException $failure) {
            throw CollabProblems::validation($failure->getMessage());
        }

        return [
            'data' => self::formatSuggestion($proposal),
            'etag' => $proposal->etag(),
        ];
    }

    public function decideSuggestion(
        ScopeContext $scope,
        object $actor,
        string $nodeId,
        string $suggestionId,
        int $generation,
        int $version,
        string $commandId,
        bool $accept,
    ): array {
        $decision = $this->suggestions->decide($scope, self::authorizable($actor), $nodeId, $suggestionId, $generation, $version, $commandId, $accept);

        return [
            'data' => self::formatSuggestion($decision),
            'status' => $decision->isPendingJournal() ? 202 : 200,
            'etag' => $decision->etag(),
        ];
    }

    public function pagePins(ScopeContext $scope, object $actor, string $nodeId, int $limit, ?string $cursor): array
    {
        $page = $this->pins->page($scope, self::authorizable($actor), $nodeId, new ListOptions($limit, $cursor));

        return [
            'data' => array_map(self::formatPin(...), $page->items),
            'next_cursor' => $page->nextCursor,
        ];
    }

    public function pinRevision(ScopeContext $scope, object $actor, string $nodeId, string $revisionId): array
    {
        return self::formatPin($this->pins->pin($scope, self::authorizable($actor), $nodeId, $revisionId));
    }

    public function unpinRevision(ScopeContext $scope, object $actor, string $nodeId, string $revisionId): void
    {
        $this->pins->unpin($scope, self::authorizable($actor), $nodeId, $revisionId);
    }

    private static function authorizable(object $actor): Authorizable
    {
        if (!$actor instanceof Authorizable) {
            throw CollabProblems::fromCode('files_scope_required', 403, detail: 'Files request scope is required.');
        }

        return $actor;
    }

    /** @return array<string, mixed> */
    private static function formatComment(AnchoredCommentData $data): array
    {
        $comment = $data->comment;
        $anchor = $data->anchor;

        return [
            'id' => $comment->id,
            'node_id' => $comment->nodeId,
            'parent_id' => $comment->parentId,
            'actor_id' => $comment->authorId,
            'body' => $comment->body,
            'version' => $comment->version,
            'created_at' => $comment->createdAt->format(DATE_ATOM),
            'edited_at' => $data->editedAt?->format(DATE_ATOM),
            'resolved_at' => $comment->resolvedAt?->format(DATE_ATOM),
            'archived_at' => $data->archivedAt?->format(DATE_ATOM),
            'anchor' => $anchor === null ? null : [
                'id' => $anchor->id,
                'generation' => $anchor->generation,
                'source_position' => $anchor->sourcePosition,
                'schema_version' => $anchor->schemaVersion,
                'block_id' => $anchor->blockId,
                'selector_kind' => $anchor->selectorKind->value,
                'selector_payload' => $anchor->selectorPayload,
                'quote_text' => $anchor->quoteText,
                'state' => $anchor->anchorState->value,
                'version' => $anchor->version,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function formatPin(RevisionPinData $pin): array
    {
        return [
            'revision_id' => $pin->revisionId,
            'reason' => $pin->pinReason->value,
            'source_generation' => $pin->sourceGeneration,
            'source_position' => $pin->sourcePosition,
            'pinned_at' => $pin->pinnedAt->format(DATE_ATOM),
            'expires_at' => $pin->expiresAt?->format(DATE_ATOM),
        ];
    }

    /** @return array<string, mixed> */
    private static function formatSuggestion(TextSuggestion $suggestion): array
    {
        return [
            'id' => $suggestion->id,
            'group_id' => $suggestion->groupId,
            'generation' => $suggestion->generation,
            'base_position' => $suggestion->basePosition,
            'schema_version' => $suggestion->schemaVersion,
            'kind' => $suggestion->kind,
            'block_id' => $suggestion->targetBlockId,
            'selector' => $suggestion->targetSelector,
            'payload' => $suggestion->payload,
            'state' => $suggestion->state,
            'version' => $suggestion->version,
            'decision_pending' => $suggestion->isPendingJournal(),
        ];
    }
}
