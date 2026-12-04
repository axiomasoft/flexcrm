<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Infrastructure\Persistence;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\ReservationRepository;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Reservation;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Room;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\HousekeepingStatus;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\ReservationStatus;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use PDOException;
use stdClass;
use Throwable;

/**
 * PostgreSQL 19 repository for `vert_hospitality.htl_reservations` and `htl_rooms`.
 * Translates GiST `EXCLUDE USING gist` SQLSTATE `23P01` (`ex_htl_reservations_no_room_overlap`)
 * into `409 hospitality.room_period_overlap`.
 */
final readonly class PgReservationRepository implements ReservationRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    public function findById(string $companyId, string $reservationId, bool $forUpdate = false): ?Reservation
    {
        $sql = 'SELECT id, account_id, company_id, property_id, room_type_id, room_id, rate_plan_id,
                       booking_code, stay_period::text AS stay_period, status, guest_contact_id,
                       payer_company_id, adults_count, children_count, quoted_total_minor, currency,
                       ota_channel_code, ota_external_id, created_by, created_at, updated_at
                  FROM vert_hospitality.htl_reservations
                 WHERE company_id = ?::uuid AND id = ?::uuid
                 LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->conn()->selectOne($sql, [$companyId, $reservationId]);

        return $row !== null ? self::hydrateReservation($row) : null;
    }

    public function findRoom(string $companyId, string $roomId, bool $forUpdate = false): ?Room
    {
        $sql = 'SELECT id, account_id, company_id, property_id, room_type_id, room_number, floor_label, housekeeping_status
                  FROM vert_hospitality.htl_rooms
                 WHERE company_id = ?::uuid AND id = ?::uuid
                 LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->conn()->selectOne($sql, [$companyId, $roomId]);

        return $row !== null ? self::hydrateRoom($row) : null;
    }

    public function listRoomsByProperty(string $companyId, string $propertyId, ?string $roomTypeId = null): array
    {
        $sql = 'SELECT id, account_id, company_id, property_id, room_type_id, room_number, floor_label, housekeeping_status
                  FROM vert_hospitality.htl_rooms
                 WHERE company_id = ?::uuid AND property_id = ?::uuid';
        $bindings = [$companyId, $propertyId];

        if ($roomTypeId !== null && $roomTypeId !== '') {
            $sql .= ' AND room_type_id = ?::uuid';
            $bindings[] = $roomTypeId;
        }

        $sql .= ' ORDER BY room_number ASC, id ASC';

        return array_map(self::hydrateRoom(...), $this->conn()->select($sql, $bindings));
    }

    public function listActiveOverlapping(
        string $companyId,
        string $propertyId,
        StayPeriod $period,
        ?string $roomTypeId = null,
    ): array {
        $sql = "SELECT id, account_id, company_id, property_id, room_type_id, room_id, rate_plan_id,
                       booking_code, stay_period::text AS stay_period, status, guest_contact_id,
                       payer_company_id, adults_count, children_count, quoted_total_minor, currency,
                       ota_channel_code, ota_external_id, created_by, created_at, updated_at
                  FROM vert_hospitality.htl_reservations
                 WHERE company_id = ?::uuid
                   AND property_id = ?::uuid
                   AND status NOT IN ('cancelled', 'no_show', 'voided')
                   AND stay_period && ?::daterange";
        $bindings = [$companyId, $propertyId, $period->toPgDateRange()];

        if ($roomTypeId !== null && $roomTypeId !== '') {
            $sql .= ' AND room_type_id = ?::uuid';
            $bindings[] = $roomTypeId;
        }

        $sql .= ' ORDER BY lower(stay_period) ASC, id ASC';

        return array_map(self::hydrateReservation(...), $this->conn()->select($sql, $bindings));
    }

    public function save(Reservation $reservation): Reservation
    {
        $existing = $this->findById($reservation->companyId, $reservation->id, forUpdate: true);

        try {
            if ($existing === null) {
                $this->conn()->statement(
                    'INSERT INTO vert_hospitality.htl_reservations (
                        id, account_id, company_id, property_id, room_type_id, room_id, rate_plan_id,
                        booking_code, stay_period, status, guest_contact_id, payer_company_id,
                        adults_count, children_count, quoted_total_minor, currency,
                        ota_channel_code, ota_external_id, created_by, created_at, updated_at
                    ) VALUES (
                        ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid,
                        ?, ?::daterange, ?, ?::uuid, ?::uuid,
                        ?, ?, ?, ?,
                        ?, ?, ?::uuid, ?::timestamptz, ?::timestamptz
                    )',
                    [
                        $reservation->id,
                        $reservation->accountId,
                        $reservation->companyId,
                        $reservation->propertyId,
                        $reservation->roomTypeId,
                        $reservation->roomId,
                        $reservation->ratePlanId,
                        $reservation->bookingCode,
                        $reservation->stayPeriod->toPgDateRange(),
                        $reservation->status->value,
                        $reservation->guestContactId,
                        $reservation->payerCompanyId,
                        $reservation->adultsCount,
                        $reservation->childrenCount,
                        $reservation->quotedTotalMinor,
                        $reservation->currency,
                        $reservation->otaChannelCode,
                        $reservation->otaExternalId,
                        $reservation->createdBy,
                        $reservation->createdAt->setTimezone(new DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
                        $reservation->updatedAt->setTimezone(new DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
                    ],
                );
            } else {
                $this->conn()->statement(
                    'UPDATE vert_hospitality.htl_reservations
                        SET room_id = ?::uuid,
                            stay_period = ?::daterange,
                            status = ?,
                            guest_contact_id = ?::uuid,
                            quoted_total_minor = ?,
                            updated_at = ?::timestamptz
                      WHERE company_id = ?::uuid AND id = ?::uuid',
                    [
                        $reservation->roomId,
                        $reservation->stayPeriod->toPgDateRange(),
                        $reservation->status->value,
                        $reservation->guestContactId,
                        $reservation->quotedTotalMinor,
                        $reservation->updatedAt->setTimezone(new DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
                        $reservation->companyId,
                        $reservation->id,
                    ],
                );
            }
        } catch (Throwable $error) {
            if (self::isExclusionViolation($error)) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'hospitality.room_period_overlap',
                    detail: sprintf(
                        'Room "%s" is already booked for stay period %s.',
                        $reservation->roomId ?? 'unassigned',
                        $reservation->stayPeriod->toPgDateRange(),
                    ),
                    httpStatusOverride: 409,
                    previous: $error,
                );
            }

            throw $error;
        }

        return $reservation;
    }

    public function assignRoom(string $companyId, string $reservationId, string $roomId, DateTimeImmutable $updatedAt): Reservation
    {
        $reservation = $this->findById($companyId, $reservationId, forUpdate: true)
            ?? throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'hospitality.reservation_not_found',
                detail: sprintf('Reservation "%s" was not found.', $reservationId),
            );

        if (! $reservation->status->canAssignRoom()) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'hospitality.invalid_reservation_state',
                detail: sprintf('Cannot assign room when reservation status is "%s".', $reservation->status->value),
                httpStatusOverride: 409,
            );
        }

        $room = $this->findRoom($companyId, $roomId, forUpdate: true)
            ?? throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'hospitality.room_not_found',
                detail: sprintf('Room "%s" was not found.', $roomId),
            );

        if ($room->propertyId !== $reservation->propertyId || $room->roomTypeId !== $reservation->roomTypeId) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.room_type_mismatch',
                detail: 'Assigned room must match the reservation property and room type.',
            );
        }

        try {
            $this->conn()->statement(
                'UPDATE vert_hospitality.htl_reservations
                    SET room_id = ?::uuid,
                        updated_at = ?::timestamptz
                  WHERE company_id = ?::uuid AND id = ?::uuid',
                [
                    $roomId,
                    $updatedAt->setTimezone(new DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
                    $companyId,
                    $reservationId,
                ],
            );
        } catch (Throwable $error) {
            if (self::isExclusionViolation($error)) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'hospitality.room_period_overlap',
                    detail: sprintf(
                        'Room "%s" is already occupied during %s.',
                        $roomId,
                        $reservation->stayPeriod->toPgDateRange(),
                    ),
                    httpStatusOverride: 409,
                    previous: $error,
                );
            }

            throw $error;
        }

        return $reservation->withRoom($roomId, $updatedAt);
    }

    public function updateRoomHousekeeping(string $companyId, string $roomId, HousekeepingStatus $status): void
    {
        $this->conn()->statement(
            'UPDATE vert_hospitality.htl_rooms
                SET housekeeping_status = ?
              WHERE company_id = ?::uuid AND id = ?::uuid',
            [$status->value, $companyId, $roomId],
        );
    }

    public function pseudonymizeGuestContact(
        string $accountId,
        string $companyId,
        string $guestContactId,
        string $anonymizedContactId,
    ): int {
        return $this->conn()->affectingStatement(
            'UPDATE vert_hospitality.htl_reservations
                SET guest_contact_id = ?::uuid,
                    updated_at = pg_catalog.now()
              WHERE account_id = ?::uuid
                AND company_id = ?::uuid
                AND guest_contact_id = ?::uuid',
            [$anonymizedContactId, $accountId, $companyId, $guestContactId],
        );
    }

    public static function isExclusionViolation(Throwable $error): bool
    {
        if ($error instanceof QueryException) {
            $sqlState = (string) ($error->errorInfo[0] ?? $error->getCode());
            if ($sqlState === '23P01') {
                return true;
            }
            $prev = $error->getPrevious();
            if ($prev !== null && self::isExclusionViolation($prev)) {
                return true;
            }
        }

        if ($error instanceof PDOException) {
            $sqlState = (string) ($error->errorInfo[0] ?? $error->getCode());
            if ($sqlState === '23P01') {
                return true;
            }
        }

        return $error->getCode() === '23P01' || str_contains($error->getMessage(), '23P01');
    }

    private static function hydrateReservation(mixed $row): Reservation
    {
        $d = $row instanceof stdClass ? (array) $row : (array) $row;
        $utc = new DateTimeZone('UTC');

        return new Reservation(
            id: (string) ($d['id'] ?? ''),
            accountId: (string) ($d['account_id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            propertyId: (string) ($d['property_id'] ?? ''),
            roomTypeId: (string) ($d['room_type_id'] ?? ''),
            roomId: isset($d['room_id']) && is_string($d['room_id']) && $d['room_id'] !== '' ? $d['room_id'] : null,
            ratePlanId: (string) ($d['rate_plan_id'] ?? ''),
            bookingCode: (string) ($d['booking_code'] ?? ''),
            stayPeriod: StayPeriod::fromPgDateRange((string) ($d['stay_period'] ?? '')),
            status: ReservationStatus::from((string) ($d['status'] ?? 'confirmed')),
            guestContactId: (string) ($d['guest_contact_id'] ?? ''),
            payerCompanyId: isset($d['payer_company_id']) && is_string($d['payer_company_id']) && $d['payer_company_id'] !== ''
                ? $d['payer_company_id']
                : null,
            adultsCount: (int) ($d['adults_count'] ?? 1),
            childrenCount: (int) ($d['children_count'] ?? 0),
            quotedTotalMinor: (int) ($d['quoted_total_minor'] ?? 0),
            currency: (string) ($d['currency'] ?? 'RUB'),
            otaChannelCode: isset($d['ota_channel_code']) && is_string($d['ota_channel_code']) ? $d['ota_channel_code'] : null,
            otaExternalId: isset($d['ota_external_id']) && is_string($d['ota_external_id']) ? $d['ota_external_id'] : null,
            createdBy: (string) ($d['created_by'] ?? ''),
            createdAt: new DateTimeImmutable((string) ($d['created_at'] ?? '2026-01-01T00:00:00Z'), $utc),
            updatedAt: new DateTimeImmutable((string) ($d['updated_at'] ?? '2026-01-01T00:00:00Z'), $utc),
        );
    }

    private static function hydrateRoom(mixed $row): Room
    {
        $d = $row instanceof stdClass ? (array) $row : (array) $row;

        return new Room(
            id: (string) ($d['id'] ?? ''),
            accountId: (string) ($d['account_id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            propertyId: (string) ($d['property_id'] ?? ''),
            roomTypeId: (string) ($d['room_type_id'] ?? ''),
            roomNumber: (string) ($d['room_number'] ?? ''),
            floorLabel: isset($d['floor_label']) && is_string($d['floor_label']) ? $d['floor_label'] : null,
            housekeepingStatus: HousekeepingStatus::from((string) ($d['housekeeping_status'] ?? 'clean')),
        );
    }

    private function conn(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
