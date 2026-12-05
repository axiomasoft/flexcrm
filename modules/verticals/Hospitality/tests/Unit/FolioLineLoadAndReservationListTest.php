<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexCrm\Verticals\Hospitality\Application\Queries\GetReservationInput;
use FlexCrm\Verticals\Hospitality\Application\Queries\GetReservationQuery;
use FlexCrm\Verticals\Hospitality\Application\Queries\ListReservationsInput;
use FlexCrm\Verticals\Hospitality\Application\Queries\ListReservationsQuery;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\ReservationRepository;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Reservation;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Room;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\HousekeepingStatus;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\ReservationStatus;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;
use FlexCrm\Verticals\Hospitality\Infrastructure\Persistence\PgFolioRepository;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class FolioLineLoadAndReservationListTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-9303-7000-8000-000000000001';

    private const string COMPANY_ID = '0194f3a0-9303-7000-8000-000000000002';

    private const string ACTOR_ID = '0194f3a0-9303-7000-8000-000000000003';

    private const string FOLIO_ID = '0194f3a0-9303-7000-8000-000000000010';

    private const string RESERVATION_ID = '0194f3a0-9303-7000-8000-000000000020';

    private const string ROOM_ID = '0194f3a0-9303-7000-8000-000000000030';

    public function testFolioLineLoadUsesTheCompanyFolioIndexOrder(): void
    {
        $captured = null;
        $db = $this->createMock(ConnectionInterface::class);
        $db->expects($this->once())
            ->method('select')
            ->willReturnCallback(function (string $sql, array $bindings) use (&$captured): array {
                $captured = [$sql, $bindings];

                return [(object) [
                    'id' => '0194f3a0-9303-7000-8000-000000000011',
                    'account_id' => self::ACCOUNT_ID,
                    'company_id' => self::COMPANY_ID,
                    'folio_id' => self::FOLIO_ID,
                    'charge_date' => '2026-06-01',
                    'service_code' => 'accommodation',
                    'description' => 'Night',
                    'quantity' => '1.000000',
                    'unit_price_net_minor' => 1_000_000,
                    'net_minor' => 1_000_000,
                    'vat_rate_code' => 'vat_0',
                    'vat_minor' => 0,
                    'gross_minor' => 1_000_000,
                    'created_by' => self::ACTOR_ID,
                    'created_at' => '2026-06-01T00:00:00+00:00',
                ]];
            });

        $charges = (new PgFolioRepository($db))->listCharges(self::COMPANY_ID, self::FOLIO_ID);

        self::assertIsArray($captured);
        [$sql, $bindings] = $captured;
        self::assertStringContainsString('WHERE company_id = ?::uuid AND folio_id = ?::uuid', $sql);
        self::assertStringContainsString(
            'ORDER BY vert_hospitality.htl_folio_charges.charge_date ASC',
            $sql,
        );
        self::assertStringNotContainsString('ORDER BY charge_date ASC', $sql);
        self::assertSame([self::COMPANY_ID, self::FOLIO_ID], $bindings);
        self::assertCount(1, $charges);
        self::assertSame('2026-06-01', $charges[0]->chargeDate);
        self::assertSame(1_000_000, $charges[0]->grossMinor);
    }

    public function testSchemaMigrationCreatesTheFolioLineIndex(): void
    {
        $migration = require dirname(__DIR__, 2).'/migrations/vert-hospitality/2026_12_05_000300_add_htl_folio_charges_folio_lines_index.php';
        $sql = null;
        $db = $this->createMock(ConnectionInterface::class);
        $db->expects($this->once())
            ->method('unprepared')
            ->willReturnCallback(static function (string $query) use (&$sql): bool {
                $sql = $query;

                return true;
            });

        $up = new ReflectionMethod($migration, 'upTenant');
        $up->invoke($migration, $db, new RlsPolicyBuilder($db, 'vert_hospitality'));

        self::assertIsString($sql);
        self::assertStringContainsString(
            'CREATE INDEX IF NOT EXISTS idx_htl_folio_charges_folio_lines',
            $sql,
        );
        self::assertStringContainsString(
            'ON vert_hospitality.htl_folio_charges (company_id, folio_id, charge_date, created_at, id)',
            $sql,
        );
        self::assertStringNotContainsString('DISABLE ROW LEVEL SECURITY', $sql);
    }

    public function testReservationListAndGetReadTheShippedStayAndRoom(): void
    {
        $reservation = $this->reservation();
        $repo = new class($reservation) implements ReservationRepository {
            public function __construct(private Reservation $reservation) {}

            public function findById(string $companyId, string $reservationId, bool $forUpdate = false): ?Reservation
            {
                return $companyId === $this->reservation->companyId && $reservationId === $this->reservation->id
                    ? $this->reservation
                    : null;
            }

            public function findRoom(string $companyId, string $roomId, bool $forUpdate = false): ?Room
            {
                return null;
            }

            public function listRoomsByProperty(string $companyId, string $propertyId, ?string $roomTypeId = null): array
            {
                return [];
            }

            public function listActiveOverlapping(string $companyId, string $propertyId, StayPeriod $period, ?string $roomTypeId = null): array
            {
                return [$this->reservation];
            }

            public function save(Reservation $reservation): Reservation
            {
                return $reservation;
            }

            public function assignRoom(string $companyId, string $reservationId, string $roomId, DateTimeImmutable $updatedAt): Reservation
            {
                throw new \LogicException('Unused');
            }

            public function updateRoomHousekeeping(string $companyId, string $roomId, HousekeepingStatus $status): void {}

            public function pseudonymizeGuestContact(string $accountId, string $companyId, string $guestContactId, string $anonymizedContactId): int
            {
                return 0;
            }
        };

        $listed = (new ListReservationsQuery($repo))->execute(
            new ListReservationsInput(propertyId: $reservation->propertyId, fromDate: '2026-06-01', toDate: '2026-06-05'),
            $this->context(),
        );
        self::assertSame(1, $listed->totalCount);
        self::assertSame('2026-06-01', $listed->reservations[0]->checkInDate);
        self::assertSame('2026-06-03', $listed->reservations[0]->checkOutDate);
        self::assertSame(self::ROOM_ID, $listed->reservations[0]->roomId);

        $got = (new GetReservationQuery($repo))->execute(
            new GetReservationInput(self::RESERVATION_ID),
            $this->context(),
        );
        self::assertSame(self::ROOM_ID, $got->assignedRoomId);
        self::assertSame('2026-06-01', $got->checkInDate);
        self::assertSame('2026-06-03', $got->checkOutDate);

        try {
            $_denied = (new ListReservationsQuery($repo))->execute(
                new ListReservationsInput(propertyId: $reservation->propertyId, fromDate: '2026-06-01', toDate: '2026-06-05'),
                $this->context(companyId: null),
            );
            self::fail('Expected a missing company proof to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame('hospitality.active_company_required', $problem->errorCode);
        }
    }

    private function reservation(): Reservation
    {
        $now = new DateTimeImmutable('2026-05-01T10:00:00Z', new DateTimeZone('UTC'));

        return new Reservation(
            id: self::RESERVATION_ID,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            propertyId: '0194f3a0-9303-7000-8000-000000000040',
            roomTypeId: '0194f3a0-9303-7000-8000-000000000041',
            roomId: self::ROOM_ID,
            ratePlanId: '0194f3a0-9303-7000-8000-000000000042',
            bookingCode: 'RES-LIST-1',
            stayPeriod: StayPeriod::fromDates('2026-06-01', '2026-06-03'),
            status: ReservationStatus::Confirmed,
            guestContactId: '0194f3a0-9303-7000-8000-000000000050',
            payerCompanyId: null,
            adultsCount: 1,
            childrenCount: 0,
            quotedTotalMinor: 2_000_000,
            currency: 'RUB',
            otaChannelCode: 'direct',
            otaExternalId: null,
            createdBy: self::ACTOR_ID,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    private function context(?string $companyId = self::COMPANY_ID): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: $companyId !== null ? UuidV7::fromString($companyId) : null,
            companyMode: 'single',
            visibleCompanyIds: $companyId !== null ? [$companyId] : [],
            actorUserId: UuidV7::fromString(self::ACTOR_ID),
            activeRoleId: null,
            orgScopeLtree: null,
            licensedAppSlots: ['app:hospitality'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('0194f3a0-9303-7000-8000-000000000090'),
            idempotencyKey: null,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'in_process',
        );
    }
}
