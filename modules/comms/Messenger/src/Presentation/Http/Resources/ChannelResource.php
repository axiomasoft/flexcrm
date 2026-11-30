<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ChannelResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return array_intersect_key($this->resource, array_flip([
            'id', 'company_id', 'visibility_scope', 'channel_kind', 'title', 'is_cross_company',
            'is_frozen', 'acl_version', 'last_message_seq', 'last_message_at', 'unread_count',
        ]));
    }
}
