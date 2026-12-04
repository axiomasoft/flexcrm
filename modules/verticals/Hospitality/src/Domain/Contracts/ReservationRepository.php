<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Reservation;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Room;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\HousekeepingStatus;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;

interface ReservationRepository
{
    public function findById(string $companyId, string $reservationId, bool $forUpdate = false): ?Reservation;

    public function findRoom(string $companyId, string $roomId, bool $forUpdate = false): ?Room;

    /**
     * @return list<Room>
     */
    public function listRoomsByProperty(string $companyId, string $propertyId, ?string $roomTypeId = null): array;

    /**
     * Lists active (non-cancelled, non-no_show, non-voided) reservations intersecting `$period`.
     *
     * @return list<Reservation>
     */
    public function listActiveOverlapping(
        string $companyId,
        string $propertyId,
        StayPeriod $period,
        ?string $roomTypeId = null,
    ): array;

    public function save(Reservation $reservation): Reservation;

    public function assignRoom(string $companyId, string $reservationId, string $roomId, DateTimeImmutable $updatedAt): Reservation;

    public function updateRoomHousekeeping(string $companyId, string $roomId, HousekeepingStatus $status): void;

    public function pseudonymizeGuestContact(
        string $accountId,
        string $companyId,
        string $guestContactId,
        string $anonymizedContactId,
    ): int;
}
