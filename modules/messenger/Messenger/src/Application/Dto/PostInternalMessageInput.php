<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class PostInternalMessageInput
{
    /**
     * @param list<string> $mentionedUserIds
     */
    public function __construct(
        public string $channelId,
        public string $body,
        public string $clientMessageId,
        public array $mentionedUserIds = [],
    ) {}
}
