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
use FlexCrm\Modules\Access\Infrastructure\AzGuard\OverQuotaReadOnlyRestriction;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgAppSeatProjectionRepository;
use FlexCrm\Modules\Entitlements\Application\Services\ControlPlaneSeatAllocator;
use FlexCrm\Modules\Entitlements\Application\Services\Ed25519SnapshotSigner;
use FlexCrm\Modules\Entitlements\Application\Services\OverQuotaGraceTransitionService;
use FlexCrm\Modules\Entitlements\Domain\Entities\AccountSeatPool;
use FlexCrm\Modules\Entitlements\Infrastructure\Jobs\EnforceOverQuotaGraceJob;
use FlexCrm\Modules\Entitlements\Infrastructure\Persistence\PgSeatAllocationRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Persistence\PgSeatPoolRepository;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Live PG 19 integration verification of the 14-day over-quota downgrade state machine (`E6.4 §5 #3`, `ADR-N23`, `ADR-N39`):
 * - Downgrade `app:construction` `10 -> 5` with seats `#8` and `#9` pinned (`is_pinned = true`).
 * - Days `0..13` (`grace_over_quota`): all 10 continue Read+Mutate, 11th assignment rejected (`409 entitlements.pool_not_active_for_assignment`),
 *   unassigning 1 user compresses `grace_excess_seats` from `5` to `4` (ratchet).
 * - Day 14 (`EnforceOverQuotaGraceJob`): strictly ordered by `is_pinned DESC, seat_ordinal ASC, id ASC`:
 *   - Exactly 5 seats (`#8 pinned, #9 pinned, #1, #2, #3`) remain `active` (full Read + Mutate!).
 *   - Exactly 5 excess seats (`#4, #5, #6, #7, #10`) transition to `read_only_excess` (`Read -> allowed: true, is_read_only_degraded: true`; `Mutate -> 403 entitlements.over_quota_read_only`).
 *   - Strictly 0 rows of customer data deleted; `plan:base` unaffected.
 */
#[Group('pg-integration')]
final class OverQuotaGrace14DayDowngradeTest extends TestCase
{
    private const string KEY_ID = 'flexcrm:ed25519:2026-12:entitlements-primary';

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

        $this->pdo = new PDO(
            $dsn,
            getenv('FLEXCRM_PG19_TEST_USER') ?: 'postgres',
            getenv('FLEXCRM_PG19_TEST_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $this->db = new PostgresConnection($this->pdo, getenv('FLEXCRM_PG19_TEST_DB') ?: 'flexcrm_test_e64');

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

    public function test_14_day_downgrade_10_to_5_preserves_pinned_and_active_writes_degrades_only_excess_zero_data_deleted(): void
    {
        self::assertNotNull($this->db);
        self::assertNotNull($this->pdo);

        $accountId = UuidV7::generate();
        $actorId = UuidV7::generate();
        $day0 = new DateTimeImmutable('2026-12-01T00:00:00Z');

        $this->pdo->exec(sprintf("SELECT pg_catalog.set_config('flexcrm.account_id', '%s', false)", $accountId));

        $poolRepo = new PgSeatPoolRepository($this->db);
        $allocRepo = new PgSeatAllocationRepository($this->db);
        $projRepo = new PgAppSeatProjectionRepository($this->db);
        $signer = new Ed25519SnapshotSigner();

        $notifications = [];
        $allocator = new ControlPlaneSeatAllocator(
            pools: $poolRepo,
            allocations: $allocRepo,
            signer: $signer,
            signingKid: self::KEY_ID,
            secretKeyProvider: fn (): string => $this->secretKey,
            clock: static fn (): DateTimeImmutable => $day0,
        );
        $graceService = new OverQuotaGraceTransitionService(
            pools: $poolRepo,
            allocations: $allocRepo,
            signer: $signer,
            signingKid: self::KEY_ID,
            secretKeyProvider: fn (): string => $this->secretKey,
            clock: static fn (): DateTimeImmutable => $day0,
            notificationEmitter: static function (array $notice) use (&$notifications): void {
                $notifications[] = $notice;
            },
        );
        $coordinator = new TenantSeatCustodyCoordinator(projections: $projRepo);

        // Seed plan:base (12 seats) and app:construction (10 seats).
        $this->seedPool($poolRepo, $accountId, 'plan:base', 12);
        $this->seedPool($poolRepo, $accountId, 'app:construction', 10);

        // Assign 10 users (#1..#10) to plan:base + app:construction, plus user #11 on plan:base only.
        /** @var array<int, string> $usersByOrdinal */
        $usersByOrdinal = [];
        /** @var array<int, string> $appAllocIdsByOrdinal */
        $appAllocIdsByOrdinal = [];

        for ($i = 1; $i <= 10; ++$i) {
            $uid = UuidV7::generate();
            $usersByOrdinal[$i] = $uid;

            $baseGrant = $allocator->assignBaseSeat($accountId, $uid, $actorId, 'dg-base-'.$i);
            $confirmedBase = $allocator->confirmSeatLease($accountId, $baseGrant['allocation']['id']);
            self::assertSame('active', $confirmedBase['state']);
            $coordinator->projectPoolTransition($accountId, $baseGrant['pool'], $baseGrant['reissued_allocations']);

            $appGrant = $allocator->assignAppSeat($accountId, $uid, 'app:construction', $actorId, 'dg-app-'.$i);
            $confirmedApp = $allocator->confirmSeatLease($accountId, $appGrant['allocation']['id']);
            self::assertSame('active', $confirmedApp['state']);
            $coordinator->projectPoolTransition($accountId, $appGrant['pool'], $appGrant['reissued_allocations']);

            self::assertSame($i, $appGrant['allocation']['seat_ordinal']);
            $appAllocIdsByOrdinal[$i] = $appGrant['allocation']['id'];
        }

        $user11 = UuidV7::generate();
        $base11 = $allocator->assignBaseSeat($accountId, $user11, $actorId, 'dg-base-11');
        $confirmedBase11 = $allocator->confirmSeatLease($accountId, $base11['allocation']['id']);
        self::assertSame('active', $confirmedBase11['state']);
        $coordinator->projectPoolTransition($accountId, $base11['pool'], $base11['reissued_allocations']);

        // Pin seats #8 and #9 for Day 14 survival priority.
        $pinned8 = $allocator->pinSeat($accountId, $appAllocIdsByOrdinal[8], true);
        self::assertTrue($pinned8['is_pinned']);
        $pinned9 = $allocator->pinSeat($accountId, $appAllocIdsByOrdinal[9], true);
        self::assertTrue($pinned9['is_pinned']);

        // Record customer rows in a test table to verify strictly 0 rows deleted on downgrade.
        $this->pdo->exec('CREATE TEMP TABLE IF NOT EXISTS e64_customer_sites (id int PRIMARY KEY, account_id uuid NOT NULL, title text NOT NULL)');
        for ($s = 1; $s <= 10; ++$s) {
            $this->db->statement('INSERT INTO e64_customer_sites (id, account_id, title) VALUES (?, ?, ?) ON CONFLICT DO NOTHING', [$s, $accountId, 'Site #'.$s]);
        }

        // Day 0: Downgrade app:construction 10 -> 5.
        $downgrade = $graceService->applyPurchasedSeatsChange($accountId, 'app:construction', 5, $day0);
        self::assertSame('grace_over_quota', $downgrade['pool']['pool_state']);
        self::assertSame(5, $downgrade['pool']['purchased_seats']);
        self::assertSame(10, $downgrade['pool']['assigned_seats']);
        self::assertSame(5, $downgrade['pool']['grace_excess_seats']);
        self::assertSame('2026-12-15T00:00:00Z', $downgrade['pool']['grace_ends_at']);
        self::assertNotNull($downgrade['notification']);
        self::assertSame(0, $downgrade['notification']['grace_day']);
        self::assertSame('tariffs_resolve_over_quota_seats', $downgrade['notification']['resolution_action']);

        $coordinator->projectPoolTransition($accountId, $downgrade['pool'], $downgrade['reissued_allocations']);

        // Days 0..13: All 10 existing users continue full Read + Mutate.
        $day7 = $day0->modify('+7 days');
        $snapshotDay7 = $this->signSnapshot($signer, $poolRepo, $accountId, $day7);
        $gateDay7 = new SignedTariffGate(
            publicKeysByKid: [self::KEY_ID => $this->publicKey],
            snapshotJsonResolver: static fn (): string => $snapshotDay7['jcs_json'],
            seatProjections: $projRepo,
            clock: static fn (): DateTimeImmutable => $day7->modify('+60 seconds'),
        );
        for ($i = 1; $i <= 10; ++$i) {
            $dec = $gateDay7->requireAppSeat($accountId, $usersByOrdinal[$i], 'app:construction', SignedTariffGate::INTENT_MUTATE);
            self::assertTrue($dec['allowed']);
            self::assertFalse($dec['is_read_only_degraded']);
        }

        // Milestone reminders fire on Days 0, 7, 11, 13, 14.
        $poolEntity = AccountSeatPool::fromRecord($downgrade['pool']);
        foreach ([0, 7, 11, 13, 14] as $milestoneDay) {
            $reminder = $graceService->evaluateReminderNotification($poolEntity, $day0->modify("+{$milestoneDay} days"));
            self::assertNotNull($reminder);
            self::assertSame($milestoneDay, $reminder['grace_day']);
            self::assertSame('tariffs_resolve_over_quota_seats', $reminder['resolution_action']);
        }

        // During grace_over_quota, 11th assignment is rejected with 409 entitlements.pool_not_active_for_assignment.
        try {
            $unexpected = $allocator->assignAppSeat($accountId, $user11, 'app:construction', $actorId, 'dg-app-11-blocked');
            self::fail('Expected 409 entitlements.pool_not_active_for_assignment during grace_over_quota, got: '.json_encode($unexpected));
        } catch (DomainProblem $problem) {
            self::assertSame('entitlements.pool_not_active_for_assignment', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }

        // Day 13: EnforceOverQuotaGraceJob does NOT trigger early.
        $day13Job = new EnforceOverQuotaGraceJob(asOfIso8601: $day0->modify('+13 days +23 hours')->format(DATE_ATOM));
        $day13Result = $day13Job->handle($graceService);
        self::assertSame(0, count($day13Result['transitioned_pools']));

        // Day 14: EnforceOverQuotaGraceJob enforces over_quota_enforced!
        $day14 = $day0->modify('+14 days');
        $day14Job = new EnforceOverQuotaGraceJob(asOfIso8601: $day14->format(DATE_ATOM));
        $day14Result = $day14Job->handle($graceService);
        self::assertGreaterThanOrEqual(1, count($day14Result['transitioned_pools']));

        $poolDay14 = $poolRepo->findPool($accountId, 'app:construction');
        self::assertNotNull($poolDay14);
        self::assertSame('over_quota_enforced', $poolDay14['pool_state']);
        self::assertSame(5, $poolDay14['purchased_seats']);
        self::assertSame(10, $poolDay14['assigned_seats']);
        self::assertSame(5, $poolDay14['grace_excess_seats']);

        $liveDay14 = $allocRepo->findLiveForPoolOrderedForUpdate($poolDay14['id']);
        $coordinator->projectPoolTransition($accountId, $poolDay14, $liveDay14);

        $activeOrdinals = [];
        $excessOrdinals = [];
        foreach ($liveDay14 as $row) {
            if ($row['state'] === 'active') {
                $activeOrdinals[] = $row['seat_ordinal'];
            } elseif ($row['state'] === 'read_only_excess') {
                $excessOrdinals[] = $row['seat_ordinal'];
            } else {
                self::fail('Unexpected Day 14 seat state: '.$row['state']);
            }
        }

        // Exact survival order: is_pinned DESC (#8, #9), then seat_ordinal ASC (#1, #2, #3).
        self::assertSame([8, 9, 1, 2, 3], $activeOrdinals);
        self::assertSame([4, 5, 6, 7, 10], $excessOrdinals);

        // Verify SignedTariffGate + OverQuotaReadOnlyRestriction behavior on Day 14 (ADR-N39).
        $snapshotDay14 = $this->signSnapshot($signer, $poolRepo, $accountId, $day14);
        $gateDay14 = new SignedTariffGate(
            publicKeysByKid: [self::KEY_ID => $this->publicKey],
            snapshotJsonResolver: static fn (): string => $snapshotDay14['jcs_json'],
            seatProjections: $projRepo,
            clock: static fn (): DateTimeImmutable => $day14->modify('+60 seconds'),
        );

        $catalog = new CompiledPermissionCatalog(
            version: 1,
            catalogHash: str_repeat('c', 64),
            permissions: [
                'construction.site.view' => new CompiledPermissionEntry(
                    key: 'construction.site.view',
                    domain: 'construction',
                    title: 'View Sites',
                    description: 'View sites',
                    supportedScopes: ['company'],
                    tariffSlot: 'app:construction',
                    requiresAppSeat: true,
                ),
                'construction.site.update' => new CompiledPermissionEntry(
                    key: 'construction.site.update',
                    domain: 'construction',
                    title: 'Update Sites',
                    description: 'Update sites',
                    supportedScopes: ['company'],
                    tariffSlot: 'app:construction',
                    requiresAppSeat: true,
                ),
            ],
            presets: [],
            legacyAliasMap: [],
        );
        $roRestriction = new OverQuotaReadOnlyRestriction(null, $gateDay14, $catalog);
        $tenant = TenantRef::of('account', $accountId);

        // 5 kept active users (#8, #9, #1, #2, #3) continue full Read + Mutate!
        foreach ([8, 9, 1, 2, 3] as $keptOrd) {
            $uid = $usersByOrdinal[$keptOrd];
            $mut = $gateDay14->requireAppSeat($accountId, $uid, 'app:construction', SignedTariffGate::INTENT_MUTATE);
            self::assertTrue($mut['allowed']);
            self::assertFalse($mut['is_read_only_degraded']);

            $req = AccessRequest::for(SubjectRef::of('user', $uid), PermissionKey::of('crm', 'construction.site.update'))->inTenant($tenant);
            self::assertFalse($roRestriction->check($req, $this->makeEvalContext($tenant, $uid))->denied(), "Paid active seat #{$keptOrd} must keep write access.");
        }

        // 5 read_only_excess users (#4, #5, #6, #7, #10): Read -> allowed+degraded, Mutate -> 403 entitlements.over_quota_read_only!
        foreach ([4, 5, 6, 7, 10] as $excessOrd) {
            $uid = $usersByOrdinal[$excessOrd];
            $read = $gateDay14->requireAppSeat($accountId, $uid, 'app:construction', SignedTariffGate::INTENT_READ);
            self::assertTrue($read['allowed']);
            self::assertTrue($read['is_read_only_degraded']);

            try {
                $unexpected = $gateDay14->requireAppSeat($accountId, $uid, 'app:construction', SignedTariffGate::INTENT_MUTATE);
                self::fail("Excess seat #{$excessOrd} must fail Mutate with 403 entitlements.over_quota_read_only, got: ".json_encode($unexpected));
            } catch (DomainProblem $problem) {
                self::assertSame('entitlements.over_quota_read_only', $problem->errorCode);
                self::assertSame(403, $problem->httpStatus());
            }

            $writeReq = AccessRequest::for(SubjectRef::of('user', $uid), PermissionKey::of('crm', 'construction.site.update'))->inTenant($tenant);
            self::assertTrue($roRestriction->check($writeReq, $this->makeEvalContext($tenant, $uid))->denied());
            $readReq = AccessRequest::for(SubjectRef::of('user', $uid), PermissionKey::of('crm', 'construction.site.view'))->inTenant($tenant);
            self::assertFalse($roRestriction->check($readReq, $this->makeEvalContext($tenant, $uid))->denied());
        }

        // 0 rows of customer data deleted, and plan:base completely untouched.
        $siteCount = (int) $this->db->scalar('SELECT COUNT(*) FROM e64_customer_sites WHERE account_id = ?', [$accountId]);
        self::assertSame(10, $siteCount);

        $basePoolAfter = $poolRepo->findPool($accountId, 'plan:base');
        self::assertNotNull($basePoolAfter);
        self::assertSame('active', $basePoolAfter['pool_state']);
        self::assertSame(11, $basePoolAfter['assigned_seats']);

        // Releasing active seat #1 promotes highest-priority read_only_excess (#4) to active & shrinks grace_excess_seats 5 -> 4.
        $releaseOutcome = $allocator->releaseAppSeat($accountId, $usersByOrdinal[1], 'app:construction', 'admin_revoked');
        self::assertSame(4, $releaseOutcome['pool']['grace_excess_seats']);
        self::assertCount(1, $releaseOutcome['promoted_allocations']);
        self::assertSame(4, $releaseOutcome['promoted_allocations'][0]['seat_ordinal']);
        self::assertSame('active', $releaseOutcome['promoted_allocations'][0]['state']);
    }

    public function test_grace_ratchet_compresses_excess_seats_and_self_heals_to_active(): void
    {
        self::assertNotNull($this->db);

        $accountId = UuidV7::generate();
        $actorId = UuidV7::generate();
        $day0 = new DateTimeImmutable('2026-12-01T00:00:00Z');

        $poolRepo = new PgSeatPoolRepository($this->db);
        $allocRepo = new PgSeatAllocationRepository($this->db);
        $signer = new Ed25519SnapshotSigner();
        $allocator = new ControlPlaneSeatAllocator($poolRepo, $allocRepo, $signer, self::KEY_ID, fn (): string => $this->secretKey, static fn (): DateTimeImmutable => $day0);
        $graceService = new OverQuotaGraceTransitionService($poolRepo, $allocRepo, $signer, self::KEY_ID, fn (): string => $this->secretKey, static fn (): DateTimeImmutable => $day0);

        $this->seedPool($poolRepo, $accountId, 'plan:base', 10);
        $this->seedPool($poolRepo, $accountId, 'app:construction', 10);

        $users = [];
        for ($i = 1; $i <= 10; ++$i) {
            $uid = UuidV7::generate();
            $users[$i] = $uid;
            $base = $allocator->assignBaseSeat($accountId, $uid, $actorId, 'ratchet-base-'.$i);
            $confirmedBase = $allocator->confirmSeatLease($accountId, $base['allocation']['id']);
            self::assertSame('active', $confirmedBase['state']);
            $app = $allocator->assignAppSeat($accountId, $uid, 'app:construction', $actorId, 'ratchet-app-'.$i);
            $confirmedApp = $allocator->confirmSeatLease($accountId, $app['allocation']['id']);
            self::assertSame('active', $confirmedApp['state']);
        }

        $downgrade = $graceService->applyPurchasedSeatsChange($accountId, 'app:construction', 5, $day0);
        self::assertSame(5, $downgrade['pool']['grace_excess_seats']);

        // Unassigning 1 user compresses grace_excess_seats 5 -> 4.
        $r1 = $allocator->releaseAppSeat($accountId, $users[10], 'app:construction');
        self::assertSame(4, $r1['pool']['grace_excess_seats']);
        self::assertSame('grace_over_quota', $r1['pool']['pool_state']);

        // Unassigning remaining 4 excess users self-heals pool back to 'active' with grace_excess_seats = 0.
        for ($i = 9; $i >= 6; --$i) {
            $res = $allocator->releaseAppSeat($accountId, $users[$i], 'app:construction');
        }
        $finalPool = $poolRepo->findPool($accountId, 'app:construction');
        self::assertNotNull($finalPool);
        self::assertSame('active', $finalPool['pool_state']);
        self::assertSame(0, $finalPool['grace_excess_seats']);
        self::assertNull($finalPool['grace_ends_at']);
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

    private function seedPool(PgSeatPoolRepository $poolRepo, string $accountId, string $slotKey, int $purchased): void
    {
        $poolRepo->upsertPool([
            'id' => UuidV7::generate(),
            'account_id' => $accountId,
            'trf_space_id' => null,
            'slot_key' => $slotKey,
            'edition_code' => 'standard',
            'licensing_mode' => 'per_seat_subset',
            'seat_dependency' => 'requires_base_seat',
            'purchased_seats' => $purchased,
            'min_committed_seats' => $slotKey === 'plan:base' ? 1 : 0,
            'assigned_seats' => 0,
            'grace_excess_seats' => 0,
            'pool_state' => 'active',
            'grace_started_at' => null,
            'grace_ends_at' => null,
            'pool_epoch' => 1,
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }

    /**
     * @return array{payload: array<string, mixed>, jcs_json: string, payload_sha256: string, signature_ed25519: string, signature_hex: string, size_bytes: int}
     */
    private function signSnapshot(
        Ed25519SnapshotSigner $signer,
        PgSeatPoolRepository $poolRepo,
        string $accountId,
        DateTimeImmutable $issuedAt,
    ): array {
        $pools = $poolRepo->findAllPoolsForAccount($accountId);
        $base = $pools['plan:base'];
        $app = $pools['app:construction'];

        return $signer->signSnapshot(
            accountId: $accountId,
            incarnation: 1,
            snapshotRevision: $app['pool_epoch'],
            policyEpoch: 1,
            billingState: $app['pool_state'] === 'grace_over_quota' ? 'grace_over_quota' : 'active',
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
            issuedAt: $issuedAt,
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
