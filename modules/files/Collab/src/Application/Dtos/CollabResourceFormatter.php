<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Dtos;

use FlexCrm\Modules\Collab\Domain\Exchange\DocxJob;
use Vaulter\EditorPro\Review\Data\AnchoredCommentData;
use Vaulter\EditorPro\Review\Data\RevisionPinData;
use Vaulter\EditorPro\Review\Data\TextSuggestion;

final class CollabResourceFormatter
{
    /** @return array<string, mixed> */
    public static function comment(AnchoredCommentData $data): array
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
    public static function docxJob(DocxJob $job): array
    {
        return [
            'id' => $job->id,
            'kind' => $job->kind,
            'state' => $job->state,
            'source_generation' => $job->generation,
            'source_position' => $job->position,
            'error_code' => $job->error,
        ];
    }

    /** @return array<string, mixed> */
    public static function pin(RevisionPinData $pin): array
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
    public static function suggestion(TextSuggestion $suggestion): array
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
