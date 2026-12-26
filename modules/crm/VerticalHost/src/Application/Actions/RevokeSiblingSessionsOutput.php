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
        public string $eventId = '',
        public string $deliveryState = 'delivered_unconfirmed',
        public bool $applied = false,
        public bool $needsReconciliation = false,
        public ?string $receiptStatus = null,
        public bool $duplicate = false,
        public int $attempts = 1,
    ) {}
}
