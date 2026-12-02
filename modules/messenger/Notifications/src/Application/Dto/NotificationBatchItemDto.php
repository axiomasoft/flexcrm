<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Dto;


final readonly class NotificationBatchItemDto
{
    public function __construct(
        public string $sourceEventId,
        public string $recipientUserId,
        public string $category,
        public string $urgency,
        public ?string $coalescingKey = null,
        public string $payloadJson = '{}',
    ) {}
}
