<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Domain\Entities;

use DateTimeImmutable;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\ReservationStatus;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;

final readonly class Reservation
{
    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $propertyId,
        public string $roomTypeId,
        public ?string $roomId,
        public string $ratePlanId,
        public string $bookingCode,
        public StayPeriod $stayPeriod,
        public ReservationStatus $status,
        public string $guestContactId,
        public ?string $payerCompanyId,
        public int $adultsCount,
        public int $childrenCount,
        public int $quotedTotalMinor,
        public string $currency,
        public ?string $otaChannelCode,
        public ?string $otaExternalId,
        public string $createdBy,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}

    #[\NoDiscard]
    public function withRoom(string $roomId, DateTimeImmutable $updatedAt): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            companyId: $this->companyId,
            propertyId: $this->propertyId,
            roomTypeId: $this->roomTypeId,
            roomId: $roomId,
            ratePlanId: $this->ratePlanId,
            bookingCode: $this->bookingCode,
            stayPeriod: $this->stayPeriod,
            status: $this->status,
            guestContactId: $this->guestContactId,
            payerCompanyId: $this->payerCompanyId,
            adultsCount: $this->adultsCount,
            childrenCount: $this->childrenCount,
            quotedTotalMinor: $this->quotedTotalMinor,
            currency: $this->currency,
            otaChannelCode: $this->otaChannelCode,
            otaExternalId: $this->otaExternalId,
            createdBy: $this->createdBy,
            createdAt: $this->createdAt,
            updatedAt: $updatedAt,
        );
    }

    #[\NoDiscard]
    public function withStatus(ReservationStatus $status, DateTimeImmutable $updatedAt): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            companyId: $this->companyId,
            propertyId: $this->propertyId,
            roomTypeId: $this->roomTypeId,
            roomId: $this->roomId,
            ratePlanId: $this->ratePlanId,
            bookingCode: $this->bookingCode,
            stayPeriod: $this->stayPeriod,
            status: $status,
            guestContactId: $this->guestContactId,
            payerCompanyId: $this->payerCompanyId,
            adultsCount: $this->adultsCount,
            childrenCount: $this->childrenCount,
            quotedTotalMinor: $this->quotedTotalMinor,
            currency: $this->currency,
            otaChannelCode: $this->otaChannelCode,
            otaExternalId: $this->otaExternalId,
            createdBy: $this->createdBy,
            createdAt: $this->createdAt,
            updatedAt: $updatedAt,
        );
    }
}
