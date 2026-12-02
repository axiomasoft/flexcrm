<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class MessengerMessageItemDto
{
    public function __construct(
        public string $messageId,
        public string $channelId,
        public string $senderUserId,
        public string $body,
        public int $position,
        public string $messageVisibility,
        public string $createdAt,
    ) {}
}
