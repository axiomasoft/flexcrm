<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Events;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Events\DomainEvent;
use FlexChassis\Kernel\Identifiers\UuidV7;

/**
 * Outbox domain event emitted when two Sales counterparties are merged (`core.entity.merged.v1` + `sales.entity.merged.v1`).
 */
final readonly class EntityMergedEvent implements DomainEvent
{
    public const string CORE_EVENT_TYPE = 'core.entity.merged.v1';

    public const string SALES_EVENT_TYPE = 'sales.entity.merged.v1';

    private string $eventId;

    private DateTimeImmutable $occurredAt;

    public function __construct(
        public string $accountId,
        public string $companyId,
        public string $entityKind,
        public string $sourceId,
        public string $targetId,
        public string $mergeOperationId,
        public int $survivingAclVersion,
        ?string $eventId = null,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        $this->eventId = $eventId ?? UuidV7::generate();
        $this->occurredAt = ($occurredAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
    }

    public function eventId(): string
    {
        return $this->eventId;
    }

    public function eventType(): string
    {
        return self::CORE_EVENT_TYPE;
    }

    public function salesEventType(): string
    {
        return self::SALES_EVENT_TYPE;
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function orderingKey(): string
    {
        return 'sales:'.$this->entityKind.':'.$this->targetId;
    }

    public function payload(): array
    {
        return [
            'account_id' => $this->accountId,
            'company_id' => $this->companyId,
            'entity_kind' => $this->entityKind,
            'source_ref' => [
                'type' => 'sales.'.$this->entityKind,
                'id' => $this->sourceId,
            ],
            'target_ref' => [
                'type' => 'sales.'.$this->entityKind,
                'id' => $this->targetId,
            ],
            'source_id' => $this->sourceId,
            'target_id' => $this->targetId,
            'merge_operation_id' => $this->mergeOperationId,
            'surviving_acl_version' => $this->survivingAclVersion,
        ];
    }
}
