<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Dto;


final readonly class DispatchNotificationBatchInput
{
    /**
     * @param list<NotificationBatchItemDto> $items
     */
    public function __construct(
        public array $items,
    ) {}
}
