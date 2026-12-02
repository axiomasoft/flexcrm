<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class AttachmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->resource];
    }
}
