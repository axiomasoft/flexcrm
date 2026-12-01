<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Vaulter\EditorPro\Review\Data\TextSuggestion;

/** @property TextSuggestion $resource */
final class SuggestionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $suggestion = $this->resource;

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
