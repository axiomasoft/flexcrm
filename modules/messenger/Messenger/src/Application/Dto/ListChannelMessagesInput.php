<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class ListChannelMessagesInput
{
    public function __construct(
        public string $channelId,
        public ?string $cursor = null,
        public int $limit = 50,
    ) {}
}
