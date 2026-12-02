<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class MarkChannelReadOutput
{
    public function __construct(
        public string $channelId,
        public string $lastReadMessageId,
    ) {}
}
