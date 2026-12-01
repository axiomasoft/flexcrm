<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain\Omnichannel;

enum OmnichannelMessageKind: string
{
    case ExternalInbound = 'external_inbound';
    case ExternalReply = 'external_reply';
    case TemplateReply = 'template_reply';
    case InternalWhisper = 'internal_whisper';

    public function visibility(): string
    {
        return $this === self::InternalWhisper ? 'internal_only' : 'external';
    }

    public function searchVisibility(): string
    {
        return $this === self::InternalWhisper ? 'internal_whisper' : 'external_visible';
    }

    public function canEgress(): bool
    {
        return $this === self::ExternalReply || $this === self::TemplateReply;
    }

    public function metadata(): array
    {
        return ['message_kind' => $this->value, 'content' => [
            'kind' => $this === self::InternalWhisper ? 'omni.internal_whisper' : 'omni.'.$this->value,
        ], 'visibility' => $this->visibility(), 'egress_eligible' => $this->canEgress()];
    }
}
