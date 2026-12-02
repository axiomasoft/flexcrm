<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Dto;


final readonly class ListInboxNotificationsOutput
{
    /**
     * @param list<InboxNotificationItemDto> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor = null,
    ) {}
}
