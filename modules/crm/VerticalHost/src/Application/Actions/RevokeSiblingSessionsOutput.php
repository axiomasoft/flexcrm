<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

final readonly class RevokeSiblingSessionsOutput
{
    public function __construct(
        public string $webhookDeliveryId,
        public int $newAppGrantEpoch,
        public string $eventType,
        public bool $delivered,
    ) {}
}
