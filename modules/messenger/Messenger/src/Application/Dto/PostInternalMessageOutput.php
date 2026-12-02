<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class PostInternalMessageOutput
{
    public function __construct(
        public string $messageId,
        public string $channelId,
        public int $position,
        public string $messageVisibility,
    ) {}
}
