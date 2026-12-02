<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Dto;


final readonly class MarkNotificationsReadInput
{
    public function __construct(
        public ?string $notificationId = null,
    ) {}
}
