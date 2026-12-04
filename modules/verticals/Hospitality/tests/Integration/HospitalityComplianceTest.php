<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Tests\Integration;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Runtime\Operations\OperationChannel;
use FlexChassis\Runtime\Operations\OperationPipeline;
use FlexChassis\Runtime\Operations\OperationRequestEnvelope;
use FlexChassis\Runtime\Operations\PipelineHooks;
use FlexChassis\Testing\Verticals\VerticalComplianceSuite;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use FlexCrm\Verticals\Hospitality\Application\Queries\CheckAvailabilityInput;
use FlexCrm\Verticals\Hospitality\Application\Queries\CheckAvailabilityQuery;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\FolioRepository;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\RatePlanRepository;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\ReservationRepository;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Folio;
use FlexCrm\Verticals\Hospitality\Domain\Entities\FolioCharge;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Reservation;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Room;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\HousekeepingStatus;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\ReservationStatus;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;
use FlexCrm\Verticals\Hospitality\Infrastructure\Sdk\HospitalityLifecycleHook;
use Generator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use PDO;
use PDOException;
use ReflectionMethod;

final class HospitalityComplianceTest extends VerticalComplianceSuite
{
    private const string ACCOUNT_ID = '0194f3a0-9301-7000-8000-000000000001';
    private const string COMPANY_ID = '0194f3a0-9301-7000-8000-000000000002';
    private const string ACTOR_ID = '0194f3a0-9301-7000-8000-000000000003';

    private ?PDO $cachedPgPdo = null;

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
        if ($this->cachedPgPdo !== null) {
            return $this->cachedPgPdo;
        }

        $dsn = getenv('FLEXCRM_TEST_PG_DSN');
        if (! is_string($dsn) || trim($dsn) === '') {
            return null;
        }

        $user = getenv('FLEXCRM_TEST_PG_USER') ?: null;
        $pass = getenv('FLEXCRM_TEST_PG_PASSWORD') ?: null;

        // Fail loudly: never swallow PDOException when FLEXCRM_TEST_PG_DSN is configured.
        $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        $versionNum = (int) $pdo->query('SHOW server_version_num')->fetchColumn();
        self::assertGreaterThanOrEqual(190000, $versionNum, 'Hospitality requires PostgreSQL >= 19.');

        $this->bootstrapAndMigratePg19($pdo);
        $this->cachedPgPdo = $pdo;

        return $pdo;
    }

    protected function rlsConnection(): ?ConnectionInterface
    {
        $pdo = $this->activePdo();
        if ($pdo !== null) {
            return new HospitalityCompliancePdoConnection($pdo);
        }

        return new HospitalityComplianceRecordingConnection();
    }

    protected function attemptAppEntryAsOwnerWithoutPersonalSeat(): int
    {
        $repoRoot = dirname(__DIR__, 5);
        if (! class_exists(SdkManifestBridge::class)) {
            require_once $repoRoot.'/tools/src/Manifest/SdkManifestBridge.php';
        }

        $spec = (new SdkManifestBridge())->reflectOperationClass(CheckAvailabilityQuery::class);
        self::assertNotEmpty($spec->entitlements, 'CheckAvailabilityQuery must declare #[RequiresEntitlement].');
        self::assertSame('app:hospitality', $spec->entitlements[0]['appSlot'] ?? null);
        self::assertTrue((bool) ($spec->entitlements[0]['requiresUserSeat'] ?? false));

        // Account owner holds plan:base and org.seats.manage, but lacks personal app:hospitality AppSeat.
        $ownerPersonalSeats = ['plan:base'];

        $query = new CheckAvailabilityQuery(
            reservations: $this->createStub(ReservationRepository::class),
            ratePlans: $this->createStub(RatePlanRepository::class),
        );

        $db = new HospitalityComplianceRecordingConnection();
        $hooks = new PipelineHooks(
            schemaValidatorFn: static function (array $decoded, array $schema): void {},
            scopeResolverFn: static fn (OperationRequestEnvelope $env, CompiledOperationSpec $s): ScopeContext => new ScopeContext(
                gucPrefix: 'flexcrm',
                accountId: self::ACCOUNT_ID,
                incarnation: 'inc_1',
                scopeId: self::COMPANY_ID,
                scopeMode: ScopeMode::Scoped,
                visibleScopeIds: [self::COMPANY_ID],
                actorId: self::ACTOR_ID,
                activeRoleId: self::ACTOR_ID,
                searchPath: SchemaSearchPath::from(['vert_hospitality', 'access', 'ext', 'public']),
                scopeGucNoun: 'company',
                verifyBinding: false,
            ),
            tariffGateFn: static function (ScopeContext $scope, CompiledOperationSpec $s) use ($ownerPersonalSeats): void {
                foreach ($s->entitlements as $entitlement) {
                    $appSlot = $entitlement['appSlot'] ?? null;
                    $requiresSeat = (bool) ($entitlement['requiresUserSeat'] ?? false);
                    if (is_string($appSlot) && $requiresSeat && ! in_array($appSlot, $ownerPersonalSeats, true)) {
                        throw new DomainProblem(
                            category: ProblemCategory::EntitlementRequired,
                            errorCode: 'entitlements.app_seat_required',
                            detail: sprintf('Account owner lacks personal AppSeat for "%s".', $appSlot),
                            httpStatusOverride: 403,
                        );
                    }
                }
            },
            permissionGateFn: static function (ScopeContext $scope, CompiledOperationSpec $s, array $decoded): void {},
            flsWriteGuardFn: static function (ScopeContext $scope, CompiledOperationSpec $s, array $decoded): void {},
            confirmationGateFn: static function (ScopeContext $scope, CompiledOperationSpec $s, array $decoded, ?string $approvalTicket): void {},
            rateLimiterFn: static function (ScopeContext $scope, CompiledOperationSpec $s): void {},
            epochFenceVerifierFn: static function (ConnectionInterface $tx, ScopeContext $scope): void {},
            idempotencyFenceFn: static fn (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $s, string $key, string $digest): null => null,
            idempotencyStoreFn: static function (): void {},
            inputHydratorFn: static fn (string $cls, array $in): object => new CheckAvailabilityInput(
                propertyId: (string) ($in['propertyId'] ?? '0194f3a0-9301-7000-8000-000000000020'),
                checkInDate: (string) ($in['checkInDate'] ?? '2026-06-01'),
                checkOutDate: (string) ($in['checkOutDate'] ?? '2026-06-02'),
            ),
            handlerResolverFn: static fn (string $cls): object => $query,
            flsReadProjectorFn: static fn (ScopeContext $scope, CompiledOperationSpec $s, array $out): array => $out,
            dirtySetSignalerFn: static function (): void {},
            contextFactoryFn: static fn (ScopeContext $scope, OperationRequestEnvelope $env, CompiledOperationSpec $s): OperationContext => new OperationContext(
                accountId: UuidV7::fromString($scope->accountId),
                activeCompanyId: $scope->scopeId !== null ? UuidV7::fromString($scope->scopeId) : null,
                companyMode: 'single',
                visibleCompanyIds: $scope->visibleScopeIds,
                actorUserId: UuidV7::fromString($scope->actorId ?? self::ACTOR_ID),
                activeRoleId: $scope->activeRoleId !== null ? UuidV7::fromString($scope->activeRoleId) : null,
                orgScopeLtree: null,
                licensedAppSlots: $ownerPersonalSeats,
                policyEpoch: 1,
                operationId: UuidV7::fromString('0194f3a0-9301-7000-8000-000000000010'),
                idempotencyKey: $env->idempotencyKey,
                traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
                deadlineMonotonicNs: $env->deadlineMonotonicNs,
                channel: $env->channel->value,
            ),
        );

        $pipeline = new OperationPipeline($hooks, $db);
        $result = $pipeline->execute($spec, new OperationRequestEnvelope(
            channel: OperationChannel::REST,
            rawJsonBody: '',
            routeParams: [],
            queryParams: [
                'property_id' => '0194f3a0-9301-7000-8000-000000000020',
                'check_in_date' => '2026-06-01',
                'check_out_date' => '2026-06-02',
            ],
            headers: [],
            traceId: '4bf92f3577b34da6a3ce929d0e0e4736',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
        ));

        return $result->httpStatus;
    }

    public function testRlsMigrationUpAndDownExecuteWithoutSprintfErrors(): void
    {
        $rlsMigration = require dirname(__DIR__, 2).'/migrations/vert-hospitality/2026_01_01_000200_apply_vert_hospitality_rls.php';
        $recorder = new HospitalityComplianceRecordingConnection();

        $upTenant = new ReflectionMethod($rlsMigration, 'upTenant');
        $downTenant = new ReflectionMethod($rlsMigration, 'downTenant');

        $upTenant->invoke($rlsMigration, $recorder, new RlsPolicyBuilder($recorder, 'vert_hospitality'));
        $downTenant->invoke($rlsMigration, $recorder);

        $allSql = implode("\n", $recorder->statements);
        self::assertStringNotContainsString('%1$I', $allSql);
        self::assertStringContainsString('ON vert_hospitality."htl_reservations"', $allSql);
        self::assertStringContainsString('ALTER TABLE vert_hospitality."htl_reservations" DISABLE ROW LEVEL SECURITY', $allSql);
        self::assertStringContainsString("current_setting('flexcrm.read_verticals'", $allSql);
        self::assertStringContainsString("current_setting('flexcrm.write_verticals'", $allSql);
        self::assertStringContainsString('REVOKE ALL ON TABLE vert_hospitality."htl_folios" FROM PUBLIC', $allSql);
        self::assertStringContainsString('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE vert_hospitality."htl_folios" TO crm_core_runtime, crm_core_worker', $allSql);

        $pdo = $this->activePdo();
        if ($pdo !== null) {
            $pgConn = new HospitalityCompliancePdoConnection($pdo);
            $pgConn->beginTransaction();
            try {
                $downTenant->invoke($rlsMigration, $pgConn);
                $upTenant->invoke($rlsMigration, $pgConn, new RlsPolicyBuilder($pgConn, 'vert_hospitality'));
            } finally {
                $pgConn->rollBack();
            }
        }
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
        self::assertSame(1, $report['preserved_folios']);
        self::assertSame(HospitalityLifecycleHook::ANONYMIZED_GUEST_CONTACT_UUID, $reservationsStore[$resId]->guestContactId);
        // Closed folio ledger remains preserved under 402-FZ
        self::assertArrayHasKey($folioId, $foliosStore);
        self::assertSame(2_000_000, $foliosStore[$folioId]->totalGrossMinor);

        // Statutory 402-FZ purge blocker remains active for 1825 days
        $blockers = $hook->inspectPurgeBlockers(self::ACCOUNT_ID);
        self::assertCount(1, $blockers);
        self::assertSame('hospitality.folio_402fz_retention', $blockers[0]->blockerCode);
        self::assertSame('urn:flex:entity:hospitality.folio:'.$folioId, $blockers[0]->blockingEntityRef?->toUrn());
    }

    private function bootstrapAndMigratePg19(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            DO $$
            DECLARE
                r text;
            BEGIN
                FOREACH r IN ARRAY ARRAY['crm_core_owner', 'crm_core_runtime', 'crm_core_worker', 'crm_core_maintenance', 'flexcrm_archiver', 'flexcrm_replicator'] LOOP
                    IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = r) THEN
                        EXECUTE format('CREATE ROLE %I NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOBYPASSRLS', r);
                    END IF;
                END LOOP;
            END $$;
            SQL);

        $dbName = (string) $pdo->query('SELECT pg_catalog.current_database()')->fetchColumn();
        $pdo->exec(sprintf('REVOKE CREATE ON DATABASE "%s" FROM PUBLIC, crm_core_runtime', str_replace('"', '""', $dbName)));

        $pdo->exec(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS access AUTHORIZATION crm_core_owner;

            CREATE OR REPLACE FUNCTION access.ctx_account_id()
                RETURNS uuid
                LANGUAGE sql
                STABLE
                PARALLEL SAFE
                SET search_path = pg_catalog, pg_temp
            AS $fn$
                SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
            $fn$;

            CREATE OR REPLACE FUNCTION access.ctx_visible_company_ids()
                RETURNS uuid[]
                LANGUAGE sql
                STABLE
                PARALLEL SAFE
                SET search_path = pg_catalog, pg_temp
            AS $fn$
                SELECT COALESCE(
                    NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[],
                    CASE
                        WHEN NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '') IS NOT NULL
                            THEN ARRAY[NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid]
                        WHEN NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '') IS NOT NULL
                            THEN ARRAY[NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid]
                        ELSE ARRAY[]::uuid[]
                    END
                );
            $fn$;

            GRANT USAGE ON SCHEMA access TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT EXECUTE ON FUNCTION access.ctx_account_id() TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            GRANT EXECUTE ON FUNCTION access.ctx_visible_company_ids() TO crm_core_runtime, crm_core_worker, crm_core_maintenance;
            SQL);

        $pgConn = new HospitalityCompliancePdoConnection($pdo);
        $schemaMig = require dirname(__DIR__, 2).'/migrations/vert-hospitality/2026_01_01_000100_create_vert_hospitality_schema.php';
        $rlsMig = require dirname(__DIR__, 2).'/migrations/vert-hospitality/2026_01_01_000200_apply_vert_hospitality_rls.php';

        $upSchema = new ReflectionMethod($schemaMig, 'upTenant');
        $upSchema->invoke($schemaMig, $pgConn, new RlsPolicyBuilder($pgConn, 'vert_hospitality'));

        $pdo->exec(<<<'SQL'
            DO $$
            DECLARE
                t text;
            BEGIN
                FOREACH t IN ARRAY ARRAY[
                    'htl_properties',
                    'htl_room_types',
                    'htl_rooms',
                    'htl_rate_plans',
                    'htl_seasonal_rates',
                    'htl_reservations',
                    'htl_folios',
                    'htl_folio_charges'
                ] LOOP
                    EXECUTE format('ALTER TABLE vert_hospitality.%I OWNER TO crm_core_owner', t);
                END LOOP;
            END $$;
            SQL);

        $upRls = new ReflectionMethod($rlsMig, 'upTenant');
        $upRls->invoke($rlsMig, $pgConn, new RlsPolicyBuilder($pgConn, 'vert_hospitality'));

        $hasGist = $pdo->query("SELECT 1 FROM pg_catalog.pg_extension WHERE extname = 'btree_gist'")->fetchColumn();
        self::assertSame(1, (int) $hasGist, 'PostgreSQL btree_gist extension must be installed.');
    }
}

final class HospitalityComplianceRecordingConnection implements ConnectionInterface
{
    /** @var list<string> */
    public array $statements = [];

    public function table(Closure|\Illuminate\Contracts\Database\Query\Builder|string $table, ?string $as = null): Builder
    {
        throw new \LogicException('Unused');
    }

    public function raw(mixed $value): Expression
    {
        return new Expression((string) $value);
    }

    public function selectOne(string $query, array $bindings = [], bool $useReadPdo = true): mixed
    {
        if (str_contains($query, 'AS binding_ok')) {
            return (object) ['binding_ok' => true, 'backend_pid' => 4242];
        }

        return null;
    }

    public function select(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): array
    {
        return [];
    }

    public function scalar($query, $bindings = [], $useReadPdo = true): mixed
    {
        return null;
    }

    public function selectResultSets(string $query, array $bindings = [], bool $useReadPdo = true): array
    {
        return [];
    }

    public function cursor(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): Generator
    {
        yield from [];
    }

    public function insert(string $query, array $bindings = []): bool
    {
        $this->statements[] = $query;

        return true;
    }

    public function update(string $query, array $bindings = []): int
    {
        $this->statements[] = $query;

        return 0;
    }

    public function delete(string $query, array $bindings = []): int
    {
        $this->statements[] = $query;

        return 0;
    }

    public function statement(string $query, array $bindings = []): bool
    {
        $this->statements[] = $query;

        return true;
    }

    public function affectingStatement(string $query, array $bindings = []): int
    {
        $this->statements[] = $query;

        return 0;
    }

    public function unprepared(string $query): bool
    {
        $this->statements[] = $query;

        return true;
    }

    public function prepareBindings(array $bindings): array
    {
        return $bindings;
    }

    public function transaction(Closure $callback, int $attempts = 1): mixed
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

    public function pretend(Closure $callback): array
    {
        return [];
    }

    public function getDatabaseName(): string
    {
        return 'flexcrm_test_hospitality';
    }
}

final class HospitalityCompliancePdoConnection implements ConnectionInterface
{
    private int $txDepth = 0;

    public function __construct(
        private readonly PDO $pdo,
    ) {}

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function table(Closure|\Illuminate\Contracts\Database\Query\Builder|string $table, ?string $as = null): Builder
    {
        throw new \LogicException('Unused');
    }

    public function raw(mixed $value): Expression
    {
        return new Expression((string) $value);
    }

    public function selectOne(string $query, array $bindings = [], bool $useReadPdo = true): mixed
    {
        $rows = $this->select($query, $bindings, $useReadPdo);

        return $rows[0] ?? null;
    }

    public function select(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): array
    {
        $stmt = $this->pdo->prepare($query);
        self::bindValues($stmt, $bindings);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }

    public function scalar($query, $bindings = [], $useReadPdo = true): mixed
    {
        $row = $this->selectOne($query, $bindings, $useReadPdo);
        if (is_object($row)) {
            $vars = get_object_vars($row);

            return $vars === [] ? null : reset($vars);
        }

        return null;
    }

    public function selectResultSets(string $query, array $bindings = [], bool $useReadPdo = true): array
    {
        return [];
    }

    public function cursor(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): Generator
    {
        foreach ($this->select($query, $bindings, $useReadPdo) as $row) {
            yield $row;
        }
    }

    public function insert(string $query, array $bindings = []): bool
    {
        return $this->statement($query, $bindings);
    }

    public function update(string $query, array $bindings = []): int
    {
        return $this->affectingStatement($query, $bindings);
    }

    public function delete(string $query, array $bindings = []): int
    {
        return $this->affectingStatement($query, $bindings);
    }

    public function statement(string $query, array $bindings = []): bool
    {
        $stmt = $this->pdo->prepare($query);
        self::bindValues($stmt, $bindings);

        return $stmt->execute();
    }

    public function affectingStatement(string $query, array $bindings = []): int
    {
        $stmt = $this->pdo->prepare($query);
        self::bindValues($stmt, $bindings);
        $stmt->execute();

        return $stmt->rowCount();
    }

    public function unprepared(string $query): bool
    {
        $this->pdo->exec($query);

        return true;
    }

    public function prepareBindings(array $bindings): array
    {
        return $bindings;
    }

    public function transaction(Closure $callback, int $attempts = 1): mixed
    {
        $this->beginTransaction();
        try {
            $result = $callback($this);
            $this->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->rollBack();
            throw $e;
        }
    }

    public function beginTransaction(): void
    {
        if ($this->txDepth === 0) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT flexcrm_sp_'.$this->txDepth);
        }
        ++$this->txDepth;
    }

    public function commit(): void
    {
        if ($this->txDepth <= 0) {
            return;
        }
        --$this->txDepth;
        if ($this->txDepth === 0) {
            $this->pdo->commit();
        } else {
            $this->pdo->exec('RELEASE SAVEPOINT flexcrm_sp_'.$this->txDepth);
        }
    }

    public function rollBack(): void
    {
        if ($this->txDepth <= 0) {
            return;
        }
        --$this->txDepth;
        if ($this->txDepth === 0) {
            $this->pdo->rollBack();
        } else {
            $this->pdo->exec('ROLLBACK TO SAVEPOINT flexcrm_sp_'.$this->txDepth);
        }
    }

    public function transactionLevel(): int
    {
        return $this->txDepth;
    }

    public function pretend(Closure $callback): array
    {
        return [];
    }

    public function getDatabaseName(): string
    {
        return (string) $this->pdo->query('SELECT pg_catalog.current_database()')->fetchColumn();
    }

    /**
     * @param \PDOStatement $stmt
     * @param array<array-key, mixed> $bindings
     */
    private static function bindValues(\PDOStatement $stmt, array $bindings): void
    {
        $idx = 1;
        foreach ($bindings as $val) {
            $type = match (true) {
                is_bool($val) => PDO::PARAM_BOOL,
                is_int($val) => PDO::PARAM_INT,
                $val === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($idx++, $val, $type);
        }
    }
}
