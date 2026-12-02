<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class MessengerChannelItemDto
{
    public function __construct(
        public string $channelId,
        public string $kind,
        public string $visibilityScope,
        public bool $isFrozen,
        public int $lastMessageSeq,
    ) {}
}
