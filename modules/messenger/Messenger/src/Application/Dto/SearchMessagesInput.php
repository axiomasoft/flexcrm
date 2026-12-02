<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class SearchMessagesInput
{
    public function __construct(
        public string $query,
        public ?string $channelId = null,
        public int $limit = 20,
    ) {}
}
