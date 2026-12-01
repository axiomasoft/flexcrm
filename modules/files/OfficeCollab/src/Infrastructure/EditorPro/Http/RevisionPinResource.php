<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Vaulter\EditorPro\Review\Data\RevisionPinData;

/** @property RevisionPinData $resource */
final class RevisionPinResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'revision_id' => $this->resource->revisionId,
            'reason' => $this->resource->pinReason->value,
            'source_generation' => $this->resource->sourceGeneration,
            'source_position' => $this->resource->sourcePosition,
            'pinned_at' => $this->resource->pinnedAt->format(DATE_ATOM),
            'expires_at' => $this->resource->expiresAt?->format(DATE_ATOM),
        ];
    }
}
