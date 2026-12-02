<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class GetUnreadSummaryOutput
{
    public function __construct(
        public int $unreadChannels,
        public int $unreadMessages,
        public int $unreadMentions,
    ) {}
}
