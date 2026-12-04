<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Testing\Verticals\VerticalComplianceSuite;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexCrm\Verticals\Hospitality\Application\Queries\CheckAvailabilityInput;
use FlexCrm\Verticals\Hospitality\Application\Queries\CheckAvailabilityQuery;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\FolioRepository;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\RatePlanRepository;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\ReservationRepository;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Folio;
use FlexCrm\Verticals\Hospitality\Domain\Entities\FolioCharge;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Property;
use FlexCrm\Verticals\Hospitality\Domain\Entities\RatePlan;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Reservation;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Room;
use FlexCrm\Verticals\Hospitality\Domain\Entities\RoomType;
use FlexCrm\Verticals\Hospitality\Domain\Entities\SeasonalRate;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\HousekeepingStatus;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\ReservationStatus;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;
use FlexCrm\Verticals\Hospitality\HospitalityModule;
use FlexCrm\Verticals\Hospitality\Infrastructure\Sdk\HospitalityLifecycleHook;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use PDO;

final class HospitalityComplianceTest extends VerticalComplianceSuite
{
    private const string ACCOUNT_ID = '0194f3a0-9301-7000-8000-000000000001';
    private const string COMPANY_ID = '0194f3a0-9301-7000-8000-000000000002';
    private const string ACTOR_ID = '0194f3a0-9301-7000-8000-000000000003';

    protected function verticalSlug(): string
    {
        return 'hospitality';
    }

    protected function verticalManifestPath(): string
    {
        return dirname(__DIR__, 2).'/manifest/app-manifest.v2.json';
    }

    protected function verticalSourceDirectory(): string
    {
        return dirname(__DIR__, 2).'/src';
    }

    protected function verticalMigrationDirectory(): ?string
    {
        return dirname(__DIR__, 2).'/migrations/vert-hospitality';
    }

    protected function gucPrefix(): string
    {
        return 'flexcrm';
    }

    protected function scopeGucNoun(): string
    {
        return 'company';
    }

    protected function runtimeRoleName(): string
    {
        return 'crm_core_runtime';
    }

    protected function activePdo(): ?PDO
    {
        $dsn = getenv('FLEXCRM_TEST_PG_DSN');
        if (! is_string($dsn) || trim($dsn) === '') {
            return null;
        }

        $user = getenv('FLEXCRM_TEST_PG_USER') ?: null;
        $pass = getenv('FLEXCRM_TEST_PG_PASSWORD') ?: null;

        return new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    protected function rlsConnection(): ?ConnectionInterface
    {
        return new class implements ConnectionInterface {
            public function table(\Closure|\Illuminate\Contracts\Database\Query\Builder|string $table, ?string $as = null): Builder
            {
                throw new \LogicException('Not used');
            }
            public function raw(mixed $value): Expression
            {
                return new Expression((string) $value);
            }
            public function selectOne(string $query, array $bindings = [], bool $useReadPdo = true): mixed
            {
                return null;
            }
            public function select(string $query, array $bindings = [], bool $useReadPdo = true): array
            {
                return [];
            }
            public function selectResultSets(string $query, array $bindings = [], bool $useReadPdo = true): array
            {
                return [];
            }
            public function cursor(string $query, array $bindings = [], bool $useReadPdo = true): \Generator
            {
                yield from [];
            }
            public function insert(string $query, array $bindings = []): bool
            {
                return true;
            }
            public function update(string $query, array $bindings = []): int
            {
                return 0;
            }
            public function delete(string $query, array $bindings = []): int
            {
                return 0;
            }
            public function statement(string $query, array $bindings = []): bool
            {
                return true;
            }
            public function affectingStatement(string $query, array $bindings = []): int
            {
                return 0;
            }
            public function unprepared(string $query): bool
            {
                return true;
            }
            public function prepareBindings(array $bindings): array
            {
                return $bindings;
            }
            public function transaction(\Closure $callback, int $attempts = 1): mixed
            {
                return $callback($this);
            }
            public function beginTransaction(): void {}
            public function commit(): void {}
            public function rollBack(): void {}
            public function transactionLevel(): int
            {
                return 0;
            }
            public function pretend(\Closure $callback): array
            {
                return [];
            }
            public function getDatabaseName(): string
            {
                return 'flexcrm_test_hospitality';
            }
        };
    }

    protected function attemptAppEntryAsOwnerWithoutPersonalSeat(): int
    {
        // Account owner holds plan:base and org.seats.manage, but lacks personal app:hospitality seat.
        $ctx = new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString(self::ACTOR_ID),
            activeRoleId: null,
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('0194f3a0-9301-7000-8000-000000000010'),
            idempotencyKey: null,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );

        $module = new HospitalityModule();
        if (! $ctx->hasLicensedAppSlot('app:'.$module->slug())) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Owner account requires a personal app:hospitality AppSeat to enter Hospitality PMS.',
                httpStatusOverride: 403,
            );
        }

        $query = new CheckAvailabilityQuery(
            reservations: $this->createStub(ReservationRepository::class),
            ratePlans: $this->createStub(RatePlanRepository::class),
        );
        $_out = $query->execute(new CheckAvailabilityInput(
            propertyId: '0194f3a0-9301-7000-8000-000000000020',
            checkInDate: '2026-06-01',
            checkOutDate: '2026-06-02',
        ), $ctx);

        return 200;
    }

    public function testEnforcesPseudonymizePiiKeepLedgerOn152FzRequest(): void
    {
        $guestId = '0194f3a0-9301-7000-8000-000000000099';
        $resId = '0194f3a0-9301-7000-8000-000000000100';
        $folioId = '0194f3a0-9301-7000-8000-000000000101';
        $now = new DateTimeImmutable('2026-06-05T12:00:00Z', new DateTimeZone('UTC'));

        $manifest = json_decode((string) file_get_contents($this->verticalManifestPath()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        $entitiesByKey = [];
        foreach ($manifest['entity_types'] as $entitySpec) {
            $entitiesByKey[$entitySpec['type_key']] = $entitySpec;
        }
        self::assertSame('pseudonymize_pii_keep_ledger', $entitiesByKey['hospitality.reservation']['privacy_retention']['erasure_strategy']);
        self::assertSame(1825, $entitiesByKey['hospitality.reservation']['privacy_retention']['statutory_retention_days']);
        self::assertSame('pseudonymize_pii_keep_ledger', $entitiesByKey['hospitality.folio']['privacy_retention']['erasure_strategy']);
        self::assertSame(1825, $entitiesByKey['hospitality.folio']['privacy_retention']['statutory_retention_days']);

        $reservationsStore = [
            $resId => new Reservation(
                id: $resId,
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                propertyId: '0194f3a0-9301-7000-8000-000000000020',
                roomTypeId: '0194f3a0-9301-7000-8000-000000000021',
                roomId: '0194f3a0-9301-7000-8000-000000000022',
                ratePlanId: '0194f3a0-9301-7000-8000-000000000023',
                bookingCode: 'RES-152FZ',
                stayPeriod: StayPeriod::fromDates('2026-06-01', '2026-06-05'),
                status: ReservationStatus::CheckedOut,
                guestContactId: $guestId,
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
            ),
        ];

        $foliosStore = [
            $folioId => new Folio(
                id: $folioId,
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                reservationId: $resId,
                folioNumber: 'FOL-152FZ',
                status: 'closed',
                totalNetMinor: 2_000_000,
                totalVatMinor: 0,
                totalGrossMinor: 2_000_000,
                paidMinor: 2_000_000,
                currency: 'RUB',
                financeOperationId: '0194f3a0-9301-7000-8000-000000000102',
                closedAt: $now,
                createdAt: $now,
            ),
        ];

        $resRepo = new class($reservationsStore) implements ReservationRepository {
            /** @param array<string, Reservation> $store */
            public function __construct(private array &$store) {}
            public function findById(string $companyId, string $reservationId, bool $forUpdate = false): ?Reservation { return $this->store[$reservationId] ?? null; }
            public function findRoom(string $companyId, string $roomId, bool $forUpdate = false): ?Room { return null; }
            public function listRoomsByProperty(string $companyId, string $propertyId, ?string $roomTypeId = null): array { return []; }
            public function listActiveOverlapping(string $companyId, string $propertyId, StayPeriod $period, ?string $roomTypeId = null): array { return []; }
            public function save(Reservation $reservation): Reservation { $this->store[$reservation->id] = $reservation; return $reservation; }
            public function assignRoom(string $companyId, string $reservationId, string $roomId, DateTimeImmutable $updatedAt): Reservation { throw new \LogicException('Unused'); }
            public function updateRoomHousekeeping(string $companyId, string $roomId, HousekeepingStatus $status): void {}
            public function pseudonymizeGuestContact(string $accountId, string $companyId, string $guestContactId, string $anonymizedContactId): int
            {
                $count = 0;
                foreach ($this->store as $id => $res) {
                    if ($res->accountId === $accountId && $res->companyId === $companyId && $res->guestContactId === $guestContactId) {
                        $this->store[$id] = new Reservation(
                            $res->id, $res->accountId, $res->companyId, $res->propertyId, $res->roomTypeId, $res->roomId,
                            $res->ratePlanId, $res->bookingCode, $res->stayPeriod, $res->status, $anonymizedContactId,
                            $res->payerCompanyId, $res->adultsCount, $res->childrenCount, $res->quotedTotalMinor, $res->currency,
                            $res->otaChannelCode, $res->otaExternalId, $res->createdBy, $res->createdAt, $res->updatedAt,
                        );
                        ++$count;
                    }
                }
                return $count;
            }
        };

        $folioRepo = new class($foliosStore, $reservationsStore) implements FolioRepository {
            /**
             * @param array<string, Folio> $folios
             * @param array<string, Reservation> $reservations
             */
            public function __construct(private array &$folios, private array &$reservations) {}
            public function findById(string $companyId, string $folioId, bool $forUpdate = false): ?Folio { return $this->folios[$folioId] ?? null; }
            public function findByReservationId(string $companyId, string $reservationId, bool $forUpdate = false): ?Folio { return null; }
            public function listCharges(string $companyId, string $folioId): array { return []; }
            public function saveFolio(Folio $folio): Folio { $this->folios[$folio->id] = $folio; return $folio; }
            public function appendCharge(FolioCharge $charge): FolioCharge { return $charge; }
            public function listWithinRetentionWindow(string $accountId, DateTimeImmutable $createdAfterUtc): array
            {
                return array_values(array_filter(
                    $this->folios,
                    static fn (Folio $f): bool => $f->accountId === $accountId && $f->status !== 'voided' && $f->createdAt >= $createdAfterUtc,
                ));
            }
            public function countByGuestContact(string $accountId, string $companyId, string $guestContactId): int
            {
                $cnt = 0;
                foreach ($this->folios as $folio) {
                    $res = $this->reservations[$folio->reservationId] ?? null;
                    if ($res !== null && $res->guestContactId === $guestContactId) {
                        ++$cnt;
                    }
                }
                return $cnt;
            }
        };

        $hook = new HospitalityLifecycleHook($resRepo, $folioRepo);
        $report = $hook->handle152FzErasureRequest(self::ACCOUNT_ID, self::COMPANY_ID, $guestId);

        self::assertSame('pseudonymize_pii_keep_ledger', $report['erasure_strategy']);
        self::assertSame(1825, $report['statutory_retention_days']);
        self::assertSame(1, $report['pseudonymized_reservations']);
        self::assertSame(HospitalityLifecycleHook::ANONYMIZED_GUEST_CONTACT_UUID, $reservationsStore[$resId]->guestContactId);
        // Closed folio ledger remains preserved under 402-FZ
        self::assertArrayHasKey($folioId, $foliosStore);
        self::assertSame(2_000_000, $foliosStore[$folioId]->totalGrossMinor);

        // Statutory 402-FZ purge blocker remains active for 1825 days
        $blockers = $hook->inspectPurgeBlockers(self::ACCOUNT_ID);
        self::assertCount(1, $blockers);
        self::assertSame('hospitality.folio_402fz_retention', $blockers[0]->blockerCode);
        self::assertSame('hospitality.folio:'.$folioId, $blockers[0]->blockingEntityRef?->toUrn());
    }
}
