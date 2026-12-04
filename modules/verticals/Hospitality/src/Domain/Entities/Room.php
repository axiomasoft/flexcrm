<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Domain\Entities;

use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\HousekeepingStatus;

final readonly class Room
{
    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $propertyId,
        public string $roomTypeId,
        public string $roomNumber,
        public ?string $floorLabel,
        public HousekeepingStatus $housekeepingStatus = HousekeepingStatus::Clean,
    ) {}

    #[\NoDiscard]
    public function withHousekeepingStatus(HousekeepingStatus $status): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            companyId: $this->companyId,
            propertyId: $this->propertyId,
            roomTypeId: $this->roomTypeId,
            roomNumber: $this->roomNumber,
            floorLabel: $this->floorLabel,
            housekeepingStatus: $status,
        );
    }
}
