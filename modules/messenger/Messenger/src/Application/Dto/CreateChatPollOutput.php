<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class CreateChatPollOutput
{
    public function __construct(
        public string $pollMessageId,
        public string $channelId,
    ) {}
}
