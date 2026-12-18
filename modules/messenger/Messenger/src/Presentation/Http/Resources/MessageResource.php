<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Presentation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class MessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $message = array_intersect_key($this->resource, array_flip([
            'id', 'channel_id', 'sender_id', 'sender_type', 'body', 'position', 'created_at',
            'client_message_id', 'reply_to_id', 'reaction_summary', 'own_reactions', 'revision', 'edited_at', 'deleted',
        ]));

        if (is_array($this->resource['poll'] ?? null)) {
            $poll = $this->resource['poll'];
            $message['poll'] = [
                'question' => $poll['question'],
                'options' => array_map(static fn (array $option): array => [
                    'id' => $option['id'],
                    'label' => $option['label'],
                ], $poll['options']),
                'allow_multiselect' => $poll['allowMultiselect'],
            ];
        }

        $message['attachments'] = array_map(static fn (array $attachment): array => [
            'id' => $attachment['id'],
            'type' => $attachment['type'],
            'size_bytes' => $attachment['size_bytes'],
            'waveform' => $attachment['waveform'],
        ], $this->resource['attachments'] ?? []);

        return $message;
    }
}
