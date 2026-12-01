<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Vaulter\EditorPro\Review\Data\AnchoredCommentData;

/** @property AnchoredCommentData $resource */
final class AnchoredCommentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $comment = $this->resource->comment;
        $anchor = $this->resource->anchor;

        return [
            'id' => $comment->id,
            'node_id' => $comment->nodeId,
            'parent_id' => $comment->parentId,
            'actor_id' => $comment->authorId,
            'body' => $comment->body,
            'version' => $comment->version,
            'created_at' => $comment->createdAt->format(DATE_ATOM),
            'edited_at' => $this->resource->editedAt?->format(DATE_ATOM),
            'resolved_at' => $comment->resolvedAt?->format(DATE_ATOM),
            'archived_at' => $this->resource->archivedAt?->format(DATE_ATOM),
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
}
