<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\EditorPro\Http;

use FlexCrm\Modules\Collab\Domain\Exchange\DocxJob;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property DocxJob $resource */
final class DocxJobResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'kind' => $this->resource->kind,
            'state' => $this->resource->state,
            'source_generation' => $this->resource->generation,
            'source_position' => $this->resource->position,
            'error_code' => $this->resource->error,
        ];
    }
}
