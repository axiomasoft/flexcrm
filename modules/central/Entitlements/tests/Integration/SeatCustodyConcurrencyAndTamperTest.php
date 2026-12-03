<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Tests\Integration;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelSettings;
use AzGuard\Panels\Reads;
use AzGuard\Panels\StateRefresh;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Application\Services\TenantSeatCustodyCoordinator;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionEntry;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AppSeatEntitlementRestriction;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgAppSeatProjectionRepository;
use FlexCrm\Modules\Entitlements\Application\Services\ControlPlaneSeatAllocator;
use FlexCrm\Modules\Entitlements\Application\Services\Ed25519SnapshotSigner;
use FlexCrm\Modules\Entitlements\Application\Services\SeatCustodyReconcilerService;
use FlexCrm\Modules\Entitlements\Infrastructure\Jobs\SweepExpiredSeatLeasesJob;
use FlexCrm\Modules\Entitlements\Infrastructure\Persistence\PgSeatAllocationRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Persistence\PgSeatPoolRepository;
use Illuminate\Database\PostgresConnection;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Live PG 19 integration & concurrency verification (`E6.4 §5 #2`, `ADR-N20`, `ADR-N21`, `ADR-N39`, `S04`):
 * - Race 1: 20 parallel `assignAppSeat` on 10-seat pool -> exactly 10 succeed (`seat_ordinal 1..10`), 10 get `402`, 0 `40P01` deadlocks, 0 oversell.
 * - Race 2: At `10/10`, simultaneous `transferAppSeat(userA -> userB)` + 5 competing `assignAppSeat(userC..G)` ->
 *   transfer succeeds preserving `seat_ordinal` (`0 ms` `9/10` window), all 5 assigns get `402`, 0 `40P01` deadlocks.
 * - Race 3: Expired 30s `reserved_lease` swept by `SweepExpiredSeatLeasesJob` (`release_reason = 'lease_expired'`, `assigned_seats - 1`, `pool_epoch++`) + `SeatCustodyReconcilerService`.
 * - Negative: `releaseBaseSeat` with attached `requires_base_seat` app seat -> `409 entitlements.active_subset_app_seats_attached`;
 *   `org.user.suspended` preserves both seats; `org.user.deactivated` releases all seats atomically.
 * - Negative (No Owner Bypass): Account owner without `AppSeat(app:construction)` gets denied on `construction.site.view`
 *   while retaining access to `org.seats.manage`.
 * - Tamper guard + PG trigger `entitlements.enforce_subset_base_seat_cap()`.
 */
#[Group('pg-integration')]
final class SeatCustodyConcurrencyAndTamperTest extends TestCase
{
    private const string KEY_ID = 'flexcrm:ed25519:2026-12:entitlements-primary';

    private ?string $dsn = null;
    private string $dbUser = 'postgres';
    private string $dbPassword = '';
    private string $dbName = 'flexcrm_test_e64';
    private ?PDO $pdo = null;
    private ?PostgresConnection $db = null;
    private string $secretKey = '';
    private string $publicKey = '';

    protected function setUp(): void
    {
        parent::setUp();

        $dsn = getenv('FLEXCRM_PG19_TEST_DSN');
        if (!is_string($dsn) || $dsn === '') {
            self::fail('Live PG 19 integration DSN (FLEXCRM_PG19_TEST_DSN) is not configured.');
        }

        $this->dsn = $dsn;
        $this->dbUser = getenv('FLEXCRM_PG19_TEST_USER') ?: 'postgres';
        $this->dbPassword = getenv('FLEXCRM_PG19_TEST_PASSWORD') ?: '';
        $this->dbName = getenv('FLEXCRM_PG19_TEST_DB') ?: 'flexcrm_test_e64';

        $this->pdo = new PDO($dsn, $this->dbUser, $this->dbPassword, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $this->db = new PostgresConnection($this->pdo, $this->dbName);

        $keypair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($keypair);
        $this->publicKey = sodium_crypto_sign_publickey($keypair);

        $this->bootstrapSchemas();
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->pdo = null;
        $this->db = null;
        parent::tearDown();
    }

    public function test_race_1_twenty_parallel_assigns_on_ten_seat_pool_zero_oversell_zero_deadlock(): void
    {
        $accountId = UuidV7::generate();
        $actorId = UuidV7::generate();
        $this->seedPools($accountId, basePurchased: 25, appPurchased: 10);

        $allocator = $this->makeAllocator();
        $users = [];
        for ($i = 1; $i <= 20; ++$i) {
            $uid = UuidV7::generate();
            $users[] = $uid;
            $baseGrant = $allocator->assignBaseSeat($accountId, $uid, $actorId, 'base-race1-'.$i);
            $confirmed = $allocator->confirmSeatLease($accountId, $baseGrant['allocation']['id']);
            self::assertSame('active', $confirmed['state']);
        }

        $tasks = [];
        foreach ($users as $idx => $uid) {
            $tasks[] = [
                'op' => 'assign',
                'account_id' => $accountId,
                'user_id' => $uid,
                'slot_key' => 'app:construction',
                'actor_id' => $actorId,
                'idempotency_key' => 'race1-app-'.$idx,
            ];
        }

        $results = $this->runParallelPgWorkers($tasks);
        self::assertCount(20, $results);

        $grantedOrdinals = [];
        $exhaustedCount = 0;
        $deadlockCount = 0;

        foreach ($results as $res) {
            if ($res['status'] === 200) {
                $grantedOrdinals[] = (int) $res['seat_ordinal'];
            } elseif ($res['status'] === 402 && $res['error_code'] === 'entitlements.seat_pool_exhausted') {
                ++$exhaustedCount;
            } elseif (($res['sqlstate'] ?? '') === '40P01') {
                ++$deadlockCount;
            } else {
                self::fail('Unexpected parallel worker outcome: '.json_encode($res, JSON_THROW_ON_ERROR));
            }
        }

        sort($grantedOrdinals);
        self::assertSame(0, $deadlockCount, 'Zero PG 40P01 deadlocks permitted.');
        self::assertSame(range(1, 10), $grantedOrdinals, 'Exactly 10 seats with ordinals 1..10 must be granted.');
        self::assertSame(10, $exhaustedCount, 'Exactly 10 racing callers must receive 402 entitlements.seat_pool_exhausted.');

        $pool = $this->makePoolRepo()->findPool($accountId, 'app:construction');
        self::assertNotNull($pool);
        self::assertSame(10, $pool['assigned_seats']);
        self::assertCount(10, $this->makeAllocRepo()->findLiveForPoolOrderedForUpdate($pool['id']));
    }

    public function test_race_2_atomic_transfer_at_10_of_10_vs_5_competing_assigns_zero_window_zero_deadlock(): void
    {
        $accountId = UuidV7::generate();
        $actorId = UuidV7::generate();
        $this->seedPools($accountId, basePurchased: 20, appPurchased: 10);
        $allocator = $this->makeAllocator();

        // Fill app:construction to 10/10; prepare userB + 5 competing users C..G with base seats.
        $holders = [];
        for ($i = 1; $i <= 10; ++$i) {
            $uid = UuidV7::generate();
            $holders[] = $uid;
            $base = $allocator->assignBaseSeat($accountId, $uid, $actorId, 'r2-base-holder-'.$i);
            $confirmedBase = $allocator->confirmSeatLease($accountId, $base['allocation']['id']);
            self::assertSame('active', $confirmedBase['state']);
            $app = $allocator->assignAppSeat($accountId, $uid, 'app:construction', $actorId, 'r2-app-holder-'.$i);
            $confirmedApp = $allocator->confirmSeatLease($accountId, $app['allocation']['id']);
            self::assertSame('active', $confirmedApp['state']);
        }

        $userA = $holders[6]; // Seat ordinal 7
        $userB = UuidV7::generate();
        $baseB = $allocator->assignBaseSeat($accountId, $userB, $actorId, 'r2-base-userB');
        $confirmedB = $allocator->confirmSeatLease($accountId, $baseB['allocation']['id']);
        self::assertSame('active', $confirmedB['state']);

        $competitors = [];
        for ($i = 1; $i <= 5; ++$i) {
            $cid = UuidV7::generate();
            $competitors[] = $cid;
            $baseC = $allocator->assignBaseSeat($accountId, $cid, $actorId, 'r2-base-comp-'.$i);
            $confirmedC = $allocator->confirmSeatLease($accountId, $baseC['allocation']['id']);
            self::assertSame('active', $confirmedC['state']);
        }

        $poolBefore = $this->makePoolRepo()->findPool($accountId, 'app:construction');
        self::assertNotNull($poolBefore);
        $allocABefore = $this->makeAllocRepo()->findLiveByPoolAndUser($poolBefore['id'], $userA);
        self::assertNotNull($allocABefore);
        $expectedOrdinal = $allocABefore['seat_ordinal'];
        $oldProofA = $allocABefore['custody_proof'];
        $oldEpochA = $allocABefore['pool_epoch'];

        $tasks = [
            [
                'op' => 'transfer',
                'account_id' => $accountId,
                'from_user_id' => $userA,
                'to_user_id' => $userB,
                'slot_key' => 'app:construction',
                'actor_id' => $actorId,
                'idempotency_key' => 'r2-transfer-a-to-b',
            ],
        ];
        foreach ($competitors as $idx => $cid) {
            $tasks[] = [
                'op' => 'assign',
                'account_id' => $accountId,
                'user_id' => $cid,
                'slot_key' => 'app:construction',
                'actor_id' => $actorId,
                'idempotency_key' => 'r2-comp-assign-'.$idx,
            ];
        }

        $results = $this->runParallelPgWorkers($tasks);
        self::assertCount(6, $results);

        $transferSucceeded = false;
        $exhaustedCompetitors = 0;
        $deadlocks = 0;

        foreach ($results as $res) {
            if ($res['op'] === 'transfer' && $res['status'] === 200) {
                $transferSucceeded = true;
                self::assertSame($expectedOrdinal, (int) $res['transferred_ordinal']);
            } elseif ($res['op'] === 'assign' && $res['status'] === 402 && $res['error_code'] === 'entitlements.seat_pool_exhausted') {
                ++$exhaustedCompetitors;
            } elseif (($res['sqlstate'] ?? '') === '40P01') {
                ++$deadlocks;
            } else {
                self::fail('Unexpected transfer race outcome: '.json_encode($res, JSON_THROW_ON_ERROR));
            }
        }

        self::assertTrue($transferSucceeded, 'Atomic 10/10 transferAppSeat must succeed.');
        self::assertSame(5, $exhaustedCompetitors, 'All 5 competing assignAppSeat requests must get 402.');
        self::assertSame(0, $deadlocks, 'Zero PG 40P01 deadlocks permitted.');

        $poolAfter = $this->makePoolRepo()->findPool($accountId, 'app:construction');
        self::assertNotNull($poolAfter);
        self::assertSame(10, $poolAfter['assigned_seats']);
        self::assertGreaterThan($poolBefore['pool_epoch'], $poolAfter['pool_epoch']);

        // Confirm replaying userA's old proof fails against the bumped pool_epoch (ADR-N39).
        $signer = new Ed25519SnapshotSigner();
        $snapshot = $this->signSnapshotForAccount($signer, $accountId);
        $gate = new SignedTariffGate(
            publicKeysByKid: [self::KEY_ID => $this->publicKey],
            snapshotJsonResolver: static fn (): string => $snapshot['jcs_json'],
            seatCacheReader: static fn (string $acc, string $uid, string $slot): ?array => $uid === $userA && $slot === 'app:construction'
                ? [
                    'id' => UuidV7::generate(),
                    'account_id' => $accountId,
                    'cp_allocation_id' => $allocABefore['id'],
                    'slot_key' => 'app:construction',
                    'user_id' => $userA,
                    'seat_ordinal' => $expectedOrdinal,
                    'status' => 'active',
                    'is_pinned' => false,
                    'custody_proof' => $oldProofA,
                    'signing_kid' => self::KEY_ID,
                    'pool_epoch' => $oldEpochA,
                    'assigned_by' => $actorId,
                    'assigned_at' => '2026-12-03T12:00:00Z',
                    'revoked_at' => null,
                    'updated_at' => '2026-12-03T12:00:00Z',
                ]
                : null,
        );

        try {
            $unexpected = $gate->requireAppSeat($accountId, $userA, 'app:construction', SignedTariffGate::INTENT_READ);
            self::fail('Replayed transferred-away seat row must fail with 403 entitlements.invalid_custody_proof, got: '.json_encode($unexpected));
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.invalid_custody_proof', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }
    }

    public function test_race_3_lease_expiration_sweeper_and_reconciler_by_operation_id(): void
    {
        $accountId = UuidV7::generate();
        $userId = UuidV7::generate();
        $actorId = UuidV7::generate();
        $this->seedPools($accountId, basePurchased: 5, appPurchased: 5);

        $t0 = new DateTimeImmutable('2026-12-03T12:00:00Z');
        $allocator = $this->makeAllocator(static fn (): DateTimeImmutable => $t0);

        $baseGrant = $allocator->assignBaseSeat($accountId, $userId, $actorId, 'r3-base-1');
        $confirmedBase = $allocator->confirmSeatLease($accountId, $baseGrant['allocation']['id']);
        self::assertSame('active', $confirmedBase['state']);

        // Simulate crash right after Step 1 reserved_lease (never confirmed).
        $unconfirmed = $allocator->assignAppSeat($accountId, $userId, 'app:construction', $actorId, 'r3-app-crash');
        $epochBeforeSweep = $unconfirmed['pool']['pool_epoch'];
        self::assertSame('reserved_lease', $unconfirmed['allocation']['state']);
        self::assertSame(1, $unconfirmed['pool']['assigned_seats']);

        // Run SweepExpiredSeatLeasesJob at +31 seconds.
        $sweeperJob = new SweepExpiredSeatLeasesJob(batchLimit: 50, asOfIso8601: $t0->modify('+31 seconds')->format(DATE_ATOM));
        $swept = $sweeperJob->handle($allocator);

        self::assertGreaterThanOrEqual(1, $swept['swept_count']);
        self::assertContains($unconfirmed['allocation']['id'], $swept['swept_allocation_ids']);

        $expiredAlloc = $this->makeAllocRepo()->findById($accountId, $unconfirmed['allocation']['id']);
        self::assertNotNull($expiredAlloc);
        self::assertSame('released', $expiredAlloc['state']);
        self::assertSame('lease_expired', $expiredAlloc['release_reason']);

        $poolAfterSweep = $this->makePoolRepo()->findPool($accountId, 'app:construction');
        self::assertNotNull($poolAfterSweep);
        self::assertSame(0, $poolAfterSweep['assigned_seats']);
        self::assertSame($epochBeforeSweep + 1, $poolAfterSweep['pool_epoch']);

        // Reconciler restores the seat by operation_id when Tenant Plane later delivers outbox intent and capacity is free.
        $reconciler = new SeatCustodyReconcilerService(
            allocator: $allocator,
            pools: $this->makePoolRepo(),
            allocations: $this->makeAllocRepo(),
        );
        $opId = UuidV7::generate();
        $reconciled = $reconciler->reconcileIntentByOperationId([
            'operation_id' => $opId,
            'account_id' => $accountId,
            'event_type' => 'seat.custody.confirmed',
            'cp_allocation_id' => $unconfirmed['allocation']['id'],
            'slot_key' => 'app:construction',
            'user_id' => $userId,
            'actor_id' => $actorId,
            'pool_epoch' => $epochBeforeSweep,
        ]);

        self::assertSame('restored', $reconciled['outcome']);
        self::assertNotNull($reconciled['allocation']);
        self::assertSame('active', $reconciled['allocation']['state']);
    }

    public function test_base_seat_protection_user_lifecycle_no_owner_bypass_and_subset_cap_trigger(): void
    {
        $accountId = UuidV7::generate();
        $userId = UuidV7::generate();
        $ownerId = UuidV7::generate();
        $actorId = UuidV7::generate();
        $this->seedPools($accountId, basePurchased: 5, appPurchased: 5);

        $allocator = $this->makeAllocator();
        $base = $allocator->assignBaseSeat($accountId, $userId, $actorId, 'neg-base-1');
        $confirmedBase = $allocator->confirmSeatLease($accountId, $base['allocation']['id']);
        self::assertSame('active', $confirmedBase['state']);
        $app = $allocator->assignAppSeat($accountId, $userId, 'app:construction', $actorId, 'neg-app-1');
        $confirmedApp = $allocator->confirmSeatLease($accountId, $app['allocation']['id']);
        self::assertSame('active', $confirmedApp['state']);

        // Negative: releaseBaseSeat fails with 409 entitlements.active_subset_app_seats_attached.
        try {
            $unexpected = $allocator->releaseBaseSeat($accountId, $userId);
            self::fail('Expected 409 entitlements.active_subset_app_seats_attached, got: '.json_encode($unexpected));
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.active_subset_app_seats_attached', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }

        // org.user.suspended preserves both seats.
        $suspended = $allocator->handleUserLifecycleEvent($accountId, $userId, 'org.user.suspended');
        self::assertTrue($suspended['seats_preserved']);
        self::assertSame(0, $suspended['released_count']);
        self::assertCount(2, $this->makeAllocRepo()->findLiveForUser($accountId, $userId));

        // org.user.deactivated calls releaseAllUserSeats() and releases both seats atomically.
        $deactivated = $allocator->handleUserLifecycleEvent($accountId, $userId, 'org.user.deactivated');
        self::assertFalse($deactivated['seats_preserved']);
        self::assertSame(2, $deactivated['released_count']);
        self::assertCount(0, $this->makeAllocRepo()->findLiveForUser($accountId, $userId));

        // No Owner Bypass: owner with plan:base (no app:construction) is DENIED construction.site.view
        // while keeping PASS on org.seats.manage, and can then grant themselves app:construction.
        self::assertNotNull($this->db);
        $this->pdo?->exec(sprintf("SELECT pg_catalog.set_config('flexcrm.account_id', '%s', false)", $accountId));
        $projRepo = new PgAppSeatProjectionRepository($this->db);
        $coordinator = new TenantSeatCustodyCoordinator(
            projections: $projRepo,
            wireAssignSeat: fn (array $req): array => $allocator->assignAppSeat(
                (string) $req['account_id'],
                (string) $req['user_id'],
                (string) $req['slot_key'],
                (string) $req['actor_id'],
                (string) $req['idempotency_key'],
            ),
            wireConfirmLease: fn (string $acc, string $allocId): array => $allocator->confirmSeatLease($acc, $allocId),
        );
        $ownerBaseResult = $coordinator->assignAppSeat($accountId, $ownerId, 'plan:base', $ownerId, 'owner-base-1');
        self::assertTrue($ownerBaseResult['lease_confirmed']);

        $signer = new Ed25519SnapshotSigner();
        $snapshot = $this->signSnapshotForAccount($signer, $accountId);
        $gate = new SignedTariffGate(
            publicKeysByKid: [self::KEY_ID => $this->publicKey],
            snapshotJsonResolver: static fn (): string => $snapshot['jcs_json'],
            seatProjections: $projRepo,
        );

        $catalog = new CompiledPermissionCatalog(
            version: 1,
            catalogHash: str_repeat('b', 64),
            permissions: [
                'construction.site.view' => new CompiledPermissionEntry(
                    key: 'construction.site.view',
                    domain: 'construction',
                    title: 'View Sites',
                    description: 'View construction sites',
                    supportedScopes: ['company'],
                    tariffSlot: 'app:construction',
                    requiresAppSeat: true,
                ),
                'org.seats.manage' => new CompiledPermissionEntry(
                    key: 'org.seats.manage',
                    domain: 'org',
                    title: 'Manage Seats',
                    description: 'Assign and transfer seats',
                    supportedScopes: ['account'],
                    tariffSlot: 'plan:base',
                    requiresAppSeat: false,
                ),
            ],
            presets: [],
            legacyAliasMap: [],
        );

        $restriction = new AppSeatEntitlementRestriction(catalog: $catalog, seatChecker: null, signedTariffGate: $gate);
        self::assertFalse($restriction->exemptsSuperAdmin());

        $tenant = TenantRef::of('account', $accountId);
        $ctx = $this->makeEvalContext($tenant, $ownerId);
        $siteViewReq = AccessRequest::for(SubjectRef::of('user', $ownerId), PermissionKey::of('crm', 'construction.site.view'))->inTenant($tenant);
        $manageSeatsReq = AccessRequest::for(SubjectRef::of('user', $ownerId), PermissionKey::of('crm', 'org.seats.manage'))->inTenant($tenant);

        self::assertTrue($restriction->check($siteViewReq, $ctx)->denied(), 'Owner without AppSeat must be denied construction.site.view.');
        self::assertFalse($restriction->check($manageSeatsReq, $ctx)->denied(), 'Owner must retain access to org.seats.manage.');

        // Owner grants app:construction to self -> construction.site.view now passes!
        $ownerAppResult = $coordinator->assignAppSeat($accountId, $ownerId, 'app:construction', $ownerId, 'owner-app-1');
        self::assertTrue($ownerAppResult['lease_confirmed']);
        $snapshotAfterGrant = $this->signSnapshotForAccount($signer, $accountId);
        $gateAfter = new SignedTariffGate(
            publicKeysByKid: [self::KEY_ID => $this->publicKey],
            snapshotJsonResolver: static fn (): string => $snapshotAfterGrant['jcs_json'],
            seatProjections: $projRepo,
        );
        $restrictionAfter = new AppSeatEntitlementRestriction(catalog: $catalog, seatChecker: null, signedTariffGate: $gateAfter);
        self::assertFalse($restrictionAfter->check($siteViewReq, $ctx)->denied(), 'Owner with valid AppSeat now passes.');

        // Verify PG trigger entitlements.enforce_subset_base_seat_cap() blocks app.purchased_seats > base.purchased_seats.
        try {
            $this->db->statement(
                "UPDATE entitlements.cp_account_seat_pools SET purchased_seats = 6 WHERE account_id = ? AND slot_key = 'app:construction'",
                [$accountId],
            );
            self::fail('Expected PG trigger 23514 when subset app purchased_seats > base purchased_seats.');
        } catch (\Throwable $e) {
            self::assertStringContainsString('subset_app_exceeds_base_seats', $e->getMessage());
        }
    }

    /**
     * Spawns N real parallel PHP worker processes against live PG 19 synchronized with a start barrier.
     *
     * @param list<array<string, mixed>> $tasks
     * @return list<array<string, mixed>>
     */
    private function runParallelPgWorkers(array $tasks): array
    {
        $root = dirname(__DIR__, 5);
        $barrierFile = sys_get_temp_dir().'/e64_barrier_'.bin2hex(random_bytes(8));
        $secretHex = bin2hex($this->secretKey);

        $workerCode = <<<'PHP'
            $autoloadCandidates = [
                $argv[1].'/apps/central/vendor/autoload.php',
                $argv[1].'/apps/crm/vendor/autoload.php',
                $argv[1].'/vendor/autoload.php',
            ];
            foreach ($autoloadCandidates as $candidate) {
                if (is_file($candidate)) {
                    require_once $candidate;
                    break;
                }
            }
            $payload = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
            $barrier = $argv[3];
            while (!is_file($barrier)) {
                usleep(2000);
            }
            $pdo = new PDO($payload['dsn'], $payload['db_user'], $payload['db_pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $db = new Illuminate\Database\PostgresConnection($pdo, $payload['db_name']);
            $allocator = new FlexCrm\Modules\Entitlements\Application\Services\ControlPlaneSeatAllocator(
                pools: new FlexCrm\Modules\Entitlements\Infrastructure\Persistence\PgSeatPoolRepository($db),
                allocations: new FlexCrm\Modules\Entitlements\Infrastructure\Persistence\PgSeatAllocationRepository($db),
                signer: new FlexCrm\Modules\Entitlements\Application\Services\Ed25519SnapshotSigner(),
                signingKid: $payload['key_id'],
                secretKeyProvider: static fn (): string => (string) hex2bin($payload['secret_hex']),
            );
            try {
                if ($payload['op'] === 'assign') {
                    $grant = $allocator->assignAppSeat(
                        $payload['account_id'],
                        $payload['user_id'],
                        $payload['slot_key'],
                        $payload['actor_id'],
                        $payload['idempotency_key'],
                    );
                    echo json_encode([
                        'op' => 'assign',
                        'status' => 200,
                        'seat_ordinal' => $grant['allocation']['seat_ordinal'],
                        'allocation_id' => $grant['allocation']['id'],
                    ], JSON_THROW_ON_ERROR);
                } else {
                    $grant = $allocator->transferAppSeat(
                        $payload['account_id'],
                        $payload['from_user_id'],
                        $payload['to_user_id'],
                        $payload['slot_key'],
                        $payload['actor_id'],
                        $payload['idempotency_key'],
                    );
                    echo json_encode([
                        'op' => 'transfer',
                        'status' => 200,
                        'transferred_ordinal' => $grant['transferred_ordinal'],
                        'allocation_id' => $grant['allocation']['id'],
                    ], JSON_THROW_ON_ERROR);
                }
            } catch (FlexChassis\Kernel\Problem\DomainProblem $problem) {
                echo json_encode([
                    'op' => $payload['op'],
                    'status' => $problem->httpStatus(),
                    'error_code' => $problem->errorCode,
                ], JSON_THROW_ON_ERROR);
            } catch (Throwable $error) {
                $sqlstate = ($error instanceof PDOException || ($error->getPrevious() instanceof PDOException))
                    ? (string) ($error instanceof PDOException ? $error->getCode() : $error->getPrevious()?->getCode())
                    : '';
                echo json_encode([
                    'op' => $payload['op'],
                    'status' => 500,
                    'error_code' => 'exception',
                    'sqlstate' => $sqlstate,
                    'message' => $error->getMessage(),
                ], JSON_THROW_ON_ERROR);
            }
            PHP;

        $procs = [];
        $pipesMap = [];
        foreach ($tasks as $idx => $task) {
            $payload = $task + [
                'dsn' => $this->dsn,
                'db_user' => $this->dbUser,
                'db_pass' => $this->dbPassword,
                'db_name' => $this->dbName,
                'key_id' => self::KEY_ID,
                'secret_hex' => $secretHex,
            ];
            $cmd = [PHP_BINARY, '-r', $workerCode, $root, json_encode($payload, JSON_THROW_ON_ERROR), $barrierFile];
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($proc, 'Failed to launch parallel PG 19 worker #'.$idx);
            $procs[$idx] = $proc;
            $pipesMap[$idx] = $pipes;
        }

        // Release all workers simultaneously.
        file_put_contents($barrierFile, 'go');

        $outputs = [];
        foreach ($procs as $idx => $proc) {
            $stdout = stream_get_contents($pipesMap[$idx][1]);
            $stderr = stream_get_contents($pipesMap[$idx][2]);
            fclose($pipesMap[$idx][1]);
            fclose($pipesMap[$idx][2]);
            proc_close($proc);

            self::assertIsString($stdout);
            self::assertNotSame('', trim($stdout), 'Worker #'.$idx.' produced empty stdout. stderr='.$stderr);
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode(trim($stdout), true, 512, JSON_THROW_ON_ERROR);
            $outputs[] = $decoded;
        }

        @unlink($barrierFile);

        return $outputs;
    }

    private function bootstrapSchemas(): void
    {
        self::assertNotNull($this->pdo);
        self::assertNotNull($this->db);

        $this->pdo->exec(<<<'SQL'
            DO $$
            DECLARE
                r text;
            BEGIN
                FOREACH r IN ARRAY ARRAY[
                    'cp_owner', 'cp_runtime', 'cp_worker', 'cp_maintenance',
                    'crm_core_owner', 'crm_core_runtime', 'crm_core_worker', 'crm_core_maintenance',
                    'flexcrm_archiver', 'flexcrm_replicator'
                ] LOOP
                    IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = r) THEN
                        EXECUTE pg_catalog.format('CREATE ROLE %I NOLOGIN', r);
                    END IF;
                END LOOP;
            END $$;
            CREATE SCHEMA IF NOT EXISTS ext;
            CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA ext;
            CREATE SCHEMA IF NOT EXISTS entitlements;
            CREATE SCHEMA IF NOT EXISTS access;
            SQL);

        $root = dirname(__DIR__, 5);
        $cpMigration = require $root.'/apps/central/database/migrations/2026_12_01_000604_create_entitlements_catalog_v2_and_seat_pools.php';
        $tenantMigration = require $root.'/apps/crm/database/migrations/2026_12_01_000604_create_access_app_seat_assignments_and_caps.php';

        $this->pdo->beginTransaction();
        try {
            $cpMigration->upControlPlane($this->db);
            $upTenant = new ReflectionMethod($tenantMigration, 'upTenant');
            $upTenant->invoke($tenantMigration, $this->db, new RlsPolicyBuilder($this->db, 'access'));
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function seedPools(string $accountId, int $basePurchased, int $appPurchased): void
    {
        $poolRepo = $this->makePoolRepo();
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $poolRepo->upsertPool([
            'id' => UuidV7::generate(),
            'account_id' => $accountId,
            'trf_space_id' => null,
            'slot_key' => 'plan:base',
            'edition_code' => 'standard',
            'licensing_mode' => 'per_seat_subset',
            'seat_dependency' => 'requires_base_seat',
            'purchased_seats' => $basePurchased,
            'min_committed_seats' => 1,
            'assigned_seats' => 0,
            'grace_excess_seats' => 0,
            'pool_state' => 'active',
            'grace_started_at' => null,
            'grace_ends_at' => null,
            'pool_epoch' => 1,
            'updated_at' => $now,
        ]);
        $poolRepo->upsertPool([
            'id' => UuidV7::generate(),
            'account_id' => $accountId,
            'trf_space_id' => null,
            'slot_key' => 'app:construction',
            'edition_code' => 'standard',
            'licensing_mode' => 'per_seat_subset',
            'seat_dependency' => 'requires_base_seat',
            'purchased_seats' => $appPurchased,
            'min_committed_seats' => 0,
            'assigned_seats' => 0,
            'grace_excess_seats' => 0,
            'pool_state' => 'active',
            'grace_started_at' => null,
            'grace_ends_at' => null,
            'pool_epoch' => 1,
            'updated_at' => $now,
        ]);
    }

    /**
     * @return array{payload: array<string, mixed>, jcs_json: string, payload_sha256: string, signature_ed25519: string, signature_hex: string, size_bytes: int}
     */
    private function signSnapshotForAccount(Ed25519SnapshotSigner $signer, string $accountId): array
    {
        $pools = $this->makePoolRepo()->findAllPoolsForAccount($accountId);
        $base = $pools['plan:base'];
        $app = $pools['app:construction'];

        return $signer->signSnapshot(
            accountId: $accountId,
            incarnation: 1,
            snapshotRevision: $app['pool_epoch'],
            policyEpoch: 1,
            billingState: 'active',
            basePlan: [
                'slot_key' => 'plan:base',
                'plan_code' => 'standard',
                'purchased_seats' => $base['purchased_seats'],
                'grace_excess_seats' => $base['grace_excess_seats'],
                'pool_epoch' => $base['pool_epoch'],
                'grace_ends_at' => $base['grace_ends_at'],
            ],
            slots: [
                'app:construction' => [
                    'licensing_mode' => $app['licensing_mode'],
                    'purchased_seats' => $app['purchased_seats'],
                    'grace_excess_seats' => $app['grace_excess_seats'],
                    'pool_epoch' => $app['pool_epoch'],
                    'state' => $app['pool_state'],
                    'grace_ends_at' => $app['grace_ends_at'],
                ],
            ],
            features: ['crm.core.enabled' => true, 'construction.ks2_ks3.enabled' => true],
            limits: ['crm.contacts.limit' => 100000],
            keyId: self::KEY_ID,
            secretKey: $this->secretKey,
            issuedAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
        );
    }

    private function makePoolRepo(): PgSeatPoolRepository
    {
        self::assertNotNull($this->db);

        return new PgSeatPoolRepository($this->db);
    }

    private function makeAllocRepo(): PgSeatAllocationRepository
    {
        self::assertNotNull($this->db);

        return new PgSeatAllocationRepository($this->db);
    }

    private function makeAllocator(?\Closure $clock = null): ControlPlaneSeatAllocator
    {
        return new ControlPlaneSeatAllocator(
            pools: $this->makePoolRepo(),
            allocations: $this->makeAllocRepo(),
            signer: new Ed25519SnapshotSigner(),
            signingKid: self::KEY_ID,
            secretKeyProvider: fn (): string => $this->secretKey,
            clock: $clock,
        );
    }

    private function makeEvalContext(TenantRef $tenant, string $actorId): EvaluationContext
    {
        $panel = new Panel(
            id: 'crm',
            label: 'CRM',
            default: true,
            settings: new PanelSettings(null, null, 300, 1, Reads::Primary, StateRefresh::Request, false, []),
            subjectModels: [],
            pluginIds: [],
        );
        $scope = AccessScope::in($tenant);
        $ctx = $this->createMock(EvaluationContext::class);
        $ctx->method('panel')->willReturn($panel);
        $ctx->method('scope')->willReturn($scope);
        $ctx->method('scopes')->willReturn([$scope->context]);
        $ctx->method('now')->willReturn(new DateTimeImmutable());
        $ctx->method('actor')->willReturn(ActorRef::of('user', $actorId));

        return $ctx;
    }
}
