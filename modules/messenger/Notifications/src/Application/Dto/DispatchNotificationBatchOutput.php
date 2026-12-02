<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Dto;


final readonly class DispatchNotificationBatchOutput
{
    public function __construct(
        public int $acceptedCount,
    ) {}
}
