<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Dto;


final readonly class ListInboxNotificationsInput
{
    public function __construct(
        public bool $unreadOnly = false,
        public ?string $beforeId = null,
        public int $limit = 50,
    ) {}
}
