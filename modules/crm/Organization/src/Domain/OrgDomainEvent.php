<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Domain;

use DateTimeImmutable;
use FlexChassis\Kernel\Events\DomainEvent;

final readonly class OrgDomainEvent implements DomainEvent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        private string $eventId,
        private string $eventType,
        private DateTimeImmutable $occurredAt,
        private string $orderingKey,
        private array $payload,
        private int $schemaVersion = 1,
    ) {}

    public function eventId(): string
    {
        return $this->eventId;
    }

    public function eventType(): string
    {
        return $this->eventType;
    }

    public function schemaVersion(): int
    {
        return $this->schemaVersion;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function orderingKey(): string
    {
        return $this->orderingKey;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->payload;
    }
}
