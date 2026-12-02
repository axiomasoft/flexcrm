<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Dto;


final readonly class InboxNotificationItemDto
{
    public function __construct(
        public string $notificationId,
        public string $category,
        public string $urgency,
        public bool $isMandatoryImmediate,
        public int $itemCount,
        public ?string $readAt,
        public string $createdAt,
    ) {}
}
