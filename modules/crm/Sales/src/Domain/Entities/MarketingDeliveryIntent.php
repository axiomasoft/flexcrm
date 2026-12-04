<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Entities;

/**
 * Outbound marketing delivery intent persisted before remote dispatch (`sales.marketing_delivery_intents`, S05).
 */
final readonly class MarketingDeliveryIntent
{
    public function __construct(
        public string $companyId,
        public string $recipientId,
        public string $listId,
        public string $deliveryId,
        public ?string $createdAt = null,
        public ?string $cancelledAt = null,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    #[\NoDiscard]
    public static function fromRecord(array $row): self
    {
        return new self(
            companyId: (string) $row['company_id'],
            recipientId: (string) $row['recipient_id'],
            listId: (string) $row['list_id'],
            deliveryId: (string) $row['delivery_id'],
            createdAt: isset($row['created_at']) && is_string($row['created_at']) ? $row['created_at'] : null,
            cancelledAt: isset($row['cancelled_at']) && is_string($row['cancelled_at']) ? $row['cancelled_at'] : null,
        );
    }
}
