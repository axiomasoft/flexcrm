<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Dto;


final readonly class GetEntitySubscriptionOutput
{
    public function __construct(
        public string $entityType,
        public string $entityId,
        public string $subscriptionState,
    ) {}
}
