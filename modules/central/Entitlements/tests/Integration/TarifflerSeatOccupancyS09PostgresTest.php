<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Wire\WireError;
use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\Ports\DeadlineClock;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\Quotas\TarifflerSeatOccupancyHandler;
use FlexCrm\Modules\Entitlements\Infrastructure\Repositories\TarifflerSeatQuotaRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\SnapshotAuthorityGrants;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\PostgresConnection;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Meters\SeatOccupancy;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\UsageStore;
use Throwable;

/**
 * Live PostgreSQL 19 integration & concurrency tests for S09 (`Y7`, `E4.2/last-seat`):
 * 1. Two-connection barrier race at 49/50 -> exactly 1 winner (50), 1 rejected (`seat_capacity_exhausted`), 0 deadlocks;
 *    double release of winner (same key + new key) -> 49; new acquire -> 50; late release of first winner -> 50 untouched;
 *    two F1 read-only inspections -> 0 new allocations, 0 movements, 0 journal entries, 0 Aifina lease side-effects.
 * 2. Atomic owner + counter reconciliation inside one operation: wrong owner rejected (`503`);
 *    drifted `trf_pool_balances.used` vs active `trf_seat_allocations` stops new assignments (`503 seat_pool_inconsistent`)
 *    without mutating journal/allocations/movements until reconciled.
 * 3. Transaction abort before commit (rolls back cleanly; retry with same key succeeds once) and after commit
 *    (lost response replay returns original receipt even after the seat is subsequently released);
 *    duplicate acquire with a different key for an active holder fails inside TX (`409 seat_already_allocated`)
 *    with 0 phantom `trf_commands` rows; idempotency conflict returns `IdempotencyConflict`.
 * 4. Rollback compatibility: legacy `SeatOccupancy` (`a8f412a36cc0` path) reads and releases active allocations
 *    written by the updated `TarifflerSeatOccupancyHandler` with identical journal/balance/movement invariants.
 */
#[Group('pg-integration')]
final class TarifflerSeatOccupancyS09PostgresTest extends TestCase
{
    private const string CONNECTION_NAME = 's09_control_plane';
    private const string SPACE_ID = '01940000-0000-7000-8000-000000000901';
    private const string ACCOUNT_ID = '0194f3a0-0909-7000-8000-000000000001';
    private const string OTHER_ACCOUNT_ID = '0194f3a0-0909-7000-8000-000000000002';

    private string $dsn = '';
    private string $dbUser = 'postgres';
    private string $dbPassword = '';
    private string $dbName = 'flexcrm_s09';
    private ?PostgresConnection $db = null;
    private ?PostgresConnection $directDb = null;
    private string $currentDigest = '';

    protected function setUp(): void
    {
        parent::setUp();

        $dsn = getenv('FLEXCRM_PG19_TEST_DSN');
        if (!is_string($dsn) || $dsn === '') {
            self::fail('Live PG 19 integration DSN (FLEXCRM_PG19_TEST_DSN) is not configured.');
        }

        $this->dsn = $dsn;
        $user = getenv('FLEXCRM_PG19_TEST_USER');
        $this->dbUser = is_string($user) && $user !== '' ? $user : 'postgres';
        $password = getenv('FLEXCRM_PG19_TEST_PASSWORD');
        $this->dbPassword = is_string($password) ? $password : '';
        $dbName = getenv('FLEXCRM_PG19_TEST_DB');
        $this->dbName = is_string($dbName) && $dbName !== '' ? $dbName : 'flexcrm_s09';

        $this->connectAndBindFacades();
        $this->bootstrapEntitlementsSchema();
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            try {
                if ($this->db->transactionLevel() > 0) {
                    $this->db->rollBack();
                }
            } catch (Throwable) {
                // ignore
            }
        }
        $this->db = null;
        $this->directDb = null;
        Facade::clearResolvedInstances();
        parent::tearDown();
    }

    public function test_y7_and_e42_last_seat_two_connection_race_double_release_late_release_and_f1_readonly(): void
    {
        $db = $this->requireDb();
        $space = new Ref('tariffler', 'space', self::SPACE_ID);
        $account = new Ref('flexcrm', 'account', self::ACCOUNT_ID);
        $actor = new Ref('flexcrm', 'service', 'provisioning');
        $pool = $this->seedSeatPool($db, $space, $account, granted: 50, initialActive: 49);

        $beforeDeadlocks = $this->deadlocks($db);
        $contenderA = UuidV7::generate();
        $contenderB = UuidV7::generate();
        $opA = UuidV7::generate();
        $opB = UuidV7::generate();

        // Two independent PostgreSQL connections (separate child processes) racing on slot 50/50 behind a socket barrier.
        $results = $this->raceTwoConnections([
            fn (): array => $this->workerAcquire($space, $account, $actor, $pool, $contenderA, $opA),
            fn (): array => $this->workerAcquire($space, $account, $actor, $pool, $contenderB, $opB),
        ]);
        $db = $this->requireDb();

        $winners = array_values(array_filter($results, static fn (array $r): bool => $r['code'] === 'succeeded'));
        $losers = array_values(array_filter($results, static fn (array $r): bool => $r['code'] === 'rejected' && $r['reason'] === 'seat_capacity_exhausted'));

        self::assertCount(1, $winners, 'Exactly one contender must win the 50th seat: '.json_encode($results, JSON_THROW_ON_ERROR));
        self::assertCount(1, $losers, 'Exactly one contender must be rejected with seat_capacity_exhausted: '.json_encode($results, JSON_THROW_ON_ERROR));
        self::assertSame($beforeDeadlocks, $this->deadlocks($db), 'Zero PostgreSQL deadlocks expected.');

        $winnerHolder = (string) $winners[0]['holder'];
        $winnerSeatId = (string) $winners[0]['ref'];
        $winnerOpKey = (string) $winners[0]['op_key'];
        $loserOpKey = (string) $losers[0]['op_key'];
        self::assertNotSame('', $winnerSeatId);

        $handler = $this->makeHandler();
        $snapshotAfterRace = $handler->inspectOccupancy($db, $space->externalId, $account, $pool);
        self::assertTrue($snapshotAfterRace['consistent']);
        self::assertSame('50', $snapshotAfterRace['used']);
        self::assertSame(50, $snapshotAfterRace['active_count']);
        self::assertSame('0', $snapshotAfterRace['available']);
        self::assertContains($winnerSeatId, $snapshotAfterRace['active_allocation_ids']);

        // Double release of the first winner: (1) first release -> 49, (2) replay same key -> 49, (3) new key same seat -> 49.
        $releaseKey1 = UuidV7::generate();
        $rel1 = $this->runRelease($handler, $db, $space, $account, $actor, $pool, $winnerHolder, $winnerSeatId, $releaseKey1);
        self::assertSame(CommandResultCode::Succeeded, $rel1->resultCode);
        self::assertFalse($rel1->replayed);
        self::assertSame($winnerSeatId, $rel1->resultRef);

        $rel1Replay = $this->runRelease($handler, $db, $space, $account, $actor, $pool, $winnerHolder, $winnerSeatId, $releaseKey1);
        self::assertSame(CommandResultCode::Succeeded, $rel1Replay->resultCode);
        self::assertTrue($rel1Replay->replayed);
        self::assertSame($winnerSeatId, $rel1Replay->resultRef);

        $releaseKey2 = UuidV7::generate();
        $rel2 = $this->runRelease($handler, $db, $space, $account, $actor, $pool, $winnerHolder, $winnerSeatId, $releaseKey2);
        self::assertSame(CommandResultCode::Succeeded, $rel2->resultCode);
        self::assertSame($winnerSeatId, $rel2->resultRef);

        $snapshotAfterDoubleRelease = $handler->inspectOccupancy($db, $space->externalId, $account, $pool);
        self::assertTrue($snapshotAfterDoubleRelease['consistent']);
        self::assertSame('49', $snapshotAfterDoubleRelease['used']);
        self::assertSame(49, $snapshotAfterDoubleRelease['active_count']);
        self::assertSame('1', $snapshotAfterDoubleRelease['available']);
        self::assertNotContains($winnerSeatId, $snapshotAfterDoubleRelease['active_allocation_ids']);
        self::assertSame(
            1,
            $db->table('entitlements.trf_movements')
                ->where('space_id', $space->externalId)
                ->where('pool_id', $pool)
                ->where('seat_id', $winnerSeatId)
                ->where('kind', SeatOccupancy::RELEASE)
                ->count(),
            'Double release must produce exactly one release movement.',
        );

        // New acquire (same holder re-acquires the 50th seat -> brand new allocation ID).
        $newAcquireKey = UuidV7::generate();
        $newAcq = $this->runAcquire($handler, $db, $space, $account, $actor, $pool, $winnerHolder, $newAcquireKey);
        self::assertSame(CommandResultCode::Succeeded, $newAcq->resultCode);
        self::assertNotNull($newAcq->resultRef);
        self::assertNotSame($winnerSeatId, $newAcq->resultRef);
        $newSeatId = $newAcq->resultRef;

        // Late release of the first winner's allocation (both replay of releaseKey1 and a fresh key targeting winnerSeatId).
        $lateReplay = $this->runRelease($handler, $db, $space, $account, $actor, $pool, $winnerHolder, $winnerSeatId, $releaseKey1);
        self::assertSame(CommandResultCode::Succeeded, $lateReplay->resultCode);
        self::assertTrue($lateReplay->replayed);

        $lateFreshKey = UuidV7::generate();
        $lateFresh = $this->runRelease($handler, $db, $space, $account, $actor, $pool, $winnerHolder, $winnerSeatId, $lateFreshKey);
        self::assertSame(CommandResultCode::Succeeded, $lateFresh->resultCode);
        self::assertSame($winnerSeatId, $lateFresh->resultRef);

        // Wrong holder attempting to release newSeatId is rejected.
        $wrongHolderReleaseKey = UuidV7::generate();
        $wrongHolderRelease = $this->runRelease($handler, $db, $space, $account, $actor, $pool, UuidV7::generate(), $newSeatId, $wrongHolderReleaseKey);
        self::assertSame(CommandResultCode::Rejected, $wrongHolderRelease->resultCode);
        self::assertSame('seat_unavailable', $wrongHolderRelease->resultBody['reason'] ?? null);

        // Verify final state = 50, newSeatId still active, and repeated read-only inspection creates zero side effects.
        $allocCountBeforeF1 = $db->table('entitlements.trf_seat_allocations')->where('pool_id', $pool)->count();
        $moveCountBeforeF1 = $db->table('entitlements.trf_movements')->where('pool_id', $pool)->count();
        $cmdCountBeforeF1 = $db->table('entitlements.trf_commands')->where('space_id', $space->externalId)->count();

        $f1Read1 = $handler->inspectOccupancy($db, $space->externalId, $account, $pool);
        $f1Read2 = $handler->inspectOccupancy($db, $space->externalId, $account, $pool);

        self::assertSame($f1Read1, $f1Read2);
        self::assertTrue($f1Read1['consistent']);
        self::assertSame('50', $f1Read1['used']);
        self::assertSame(50, $f1Read1['active_count']);
        self::assertSame('0', $f1Read1['available']);
        self::assertContains($newSeatId, $f1Read1['active_allocation_ids']);
        self::assertNotContains($winnerSeatId, $f1Read1['active_allocation_ids']);

        self::assertSame($allocCountBeforeF1, $db->table('entitlements.trf_seat_allocations')->where('pool_id', $pool)->count());
        self::assertSame($moveCountBeforeF1, $db->table('entitlements.trf_movements')->where('pool_id', $pool)->count());
        self::assertSame($cmdCountBeforeF1, $db->table('entitlements.trf_commands')->where('space_id', $space->externalId)->count());

        // 1) Reconcile entitlements.trf_commands for every Y7 step.
        /** @var list<stdClass&object{command_kind: string, operation_key: string, result_code: string, result_ref: ?string, result_body: string}> $cmdRows */
        $cmdRows = $db->table('entitlements.trf_commands')
            ->where('space_id', $space->externalId)
            ->orderBy('recorded_at')
            ->orderBy('operation_key')
            ->get(['command_kind', 'operation_key', 'result_code', 'result_ref', 'result_body'])
            ->all();
        $commandsByKey = [];
        foreach ($cmdRows as $row) {
            /** @var array<string, mixed> $decodedBody */
            $decodedBody = json_decode($row->result_body, true, flags: JSON_THROW_ON_ERROR);
            $commandsByKey[$row->operation_key] = [
                'kind' => $row->command_kind,
                'code' => $row->result_code,
                'ref' => $row->result_ref,
                'body' => $decodedBody,
            ];
        }

        self::assertCount(7, $commandsByKey, 'Y7 must record exactly 7 distinct commands in trf_commands.');
        self::assertSame(SeatOccupancy::ACQUIRE, $commandsByKey[$winnerOpKey]['kind']);
        self::assertSame('succeeded', $commandsByKey[$winnerOpKey]['code']);
        self::assertSame($winnerSeatId, $commandsByKey[$winnerOpKey]['ref']);

        self::assertSame(SeatOccupancy::ACQUIRE, $commandsByKey[$loserOpKey]['kind']);
        self::assertSame('rejected', $commandsByKey[$loserOpKey]['code']);
        self::assertNull($commandsByKey[$loserOpKey]['ref']);
        self::assertSame('seat_capacity_exhausted', $commandsByKey[$loserOpKey]['body']['reason'] ?? null);

        self::assertSame(SeatOccupancy::RELEASE, $commandsByKey[$releaseKey1]['kind']);
        self::assertSame('succeeded', $commandsByKey[$releaseKey1]['code']);
        self::assertSame($winnerSeatId, $commandsByKey[$releaseKey1]['ref']);

        self::assertSame(SeatOccupancy::RELEASE, $commandsByKey[$releaseKey2]['kind']);
        self::assertSame('succeeded', $commandsByKey[$releaseKey2]['code']);
        self::assertSame($winnerSeatId, $commandsByKey[$releaseKey2]['ref']);

        self::assertSame(SeatOccupancy::ACQUIRE, $commandsByKey[$newAcquireKey]['kind']);
        self::assertSame('succeeded', $commandsByKey[$newAcquireKey]['code']);
        self::assertSame($newSeatId, $commandsByKey[$newAcquireKey]['ref']);

        self::assertSame(SeatOccupancy::RELEASE, $commandsByKey[$lateFreshKey]['kind']);
        self::assertSame('succeeded', $commandsByKey[$lateFreshKey]['code']);
        self::assertSame($winnerSeatId, $commandsByKey[$lateFreshKey]['ref']);

        self::assertSame(SeatOccupancy::RELEASE, $commandsByKey[$wrongHolderReleaseKey]['kind']);
        self::assertSame('rejected', $commandsByKey[$wrongHolderReleaseKey]['code']);
        self::assertNull($commandsByKey[$wrongHolderReleaseKey]['ref']);
        self::assertSame('seat_unavailable', $commandsByKey[$wrongHolderReleaseKey]['body']['reason'] ?? null);

        // 2) Reconcile live DB rows in entitlements.trf_seat_allocations with an independent snapshot computed from those rows.
        $observedAt = CommandJournal::now($db);
        /** @var list<stdClass&object{id: string, space_id: string, pool_id: string, member_ref: string, acquired_at: string, released_at: ?string}> $allAllocRows */
        $allAllocRows = $db->table('entitlements.trf_seat_allocations')
            ->where('space_id', $space->externalId)
            ->where('pool_id', $pool)
            ->orderBy('acquired_at')
            ->orderBy('id')
            ->get(['id', 'space_id', 'pool_id', 'member_ref', 'acquired_at', 'released_at'])
            ->all();
        self::assertCount(51, $allAllocRows, 'Y7 pool must hold 49 seeded + 1 released winner + 1 active new seat = 51 rows.');

        $liveActiveIds = [];
        $liveReleasedIds = [];
        $liveExport = [];
        foreach ($allAllocRows as $allocRow) {
            $acquiredAt = new DateTimeImmutable($allocRow->acquired_at);
            $releasedAt = $allocRow->released_at !== null ? new DateTimeImmutable($allocRow->released_at) : null;
            if ($acquiredAt <= $observedAt && ($releasedAt === null || $releasedAt > $observedAt)) {
                $liveActiveIds[] = $allocRow->id;
            } elseif ($releasedAt !== null && $releasedAt <= $observedAt) {
                $liveReleasedIds[] = $allocRow->id;
            }
            $liveExport[] = [
                'id' => $allocRow->id,
                'space_id' => $allocRow->space_id,
                'pool_id' => $allocRow->pool_id,
                'member_ref' => $allocRow->member_ref,
                'acquired_at' => $allocRow->acquired_at,
                'released_at' => $allocRow->released_at,
            ];
        }

        self::assertCount(50, $liveActiveIds);
        self::assertSame([$winnerSeatId], $liveReleasedIds);
        self::assertSame($f1Read1['active_allocation_ids'], $liveActiveIds);
        self::assertSame(0, max(0, 50 - count($liveActiveIds)));

        $exportPath = getenv('S09_LIVE_Y7_ROWS_OUT');
        if (is_string($exportPath) && $exportPath !== '') {
            file_put_contents($exportPath, json_encode([
                'space_id' => $space->externalId,
                'pool_id' => $pool,
                'limit' => 50,
                'observed_at' => $observedAt->format('Y-m-d\TH:i:s.u\Z'),
                'rows' => $liveExport,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        }

        // 3) Journal & movements reconciliation: net delta of movements equals active count and balance.used (50).
        $netDelta = (string) $db->table('entitlements.trf_movements')
            ->where('space_id', $space->externalId)
            ->where('pool_id', $pool)
            ->sum('delta_used');
        self::assertSame('50', $netDelta);
    }

    public function test_atomic_owner_and_counter_reconciliation_stops_new_assignments_on_drift_and_wrong_owner(): void
    {
        $db = $this->requireDb();
        $space = new Ref('tariffler', 'space', self::SPACE_ID);
        $account = new Ref('flexcrm', 'account', self::ACCOUNT_ID);
        $otherAccount = new Ref('flexcrm', 'account', self::OTHER_ACCOUNT_ID);
        $actor = new Ref('flexcrm', 'service', 'provisioning');
        $pool = $this->seedSeatPool($db, $space, $account, granted: 50, initialActive: 49);

        $handler = $this->makeHandler();

        // Foreign-account inspectOccupancy MUST fail closed without leaking balance or allocation IDs (S09-01).
        $foreignInspection = $handler->inspectOccupancy($db, $space->externalId, $otherAccount, $pool);
        self::assertSame($pool, $foreignInspection['pool_id']);
        self::assertFalse($foreignInspection['owner_matches']);
        self::assertFalse($foreignInspection['consistent']);
        self::assertNull($foreignInspection['granted']);
        self::assertNull($foreignInspection['used']);
        self::assertNull($foreignInspection['held']);
        self::assertNull($foreignInspection['available']);
        self::assertSame(0, $foreignInspection['active_count']);
        self::assertSame([], $foreignInspection['active_allocation_ids']);

        // Wrong owner rejected fail-closed with 503 control_plane_unavailable.
        try {
            $this->runAcquire($handler, $db, $space, $otherAccount, $actor, $pool, UuidV7::generate(), UuidV7::generate());
            self::fail('Expected 503 control_plane_unavailable for wrong pool owner.');
        } catch (WireError $error) {
            self::assertSame('control_plane_unavailable', $error->errorCode);
            self::assertSame(503, $error->status);
        }

        // In-TX owner swap between pre-TX poolMatches() and lockPools() is caught atomically inside changeLocked().
        $swapOpKey = UuidV7::generate();
        $swapHolder = UuidV7::generate();
        $baseVerifier = $this->makeVerifier($db);
        $directForSwap = $this->directDb;
        self::assertNotNull($directForSwap);
        $swappingVerifier = new class ($baseVerifier, $directForSwap, $space->externalId, $pool, $otherAccount) implements AuthorityVerifier {
            private bool $swapped = false;

            public function __construct(
                private readonly AuthorityVerifier $delegate,
                private readonly PostgresConnection $direct,
                private readonly string $spaceId,
                private readonly string $poolId,
                private readonly Ref $newOwner,
            ) {}

            public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
            {
                if (!$this->swapped) {
                    $this->swapped = true;
                    $this->direct->table('entitlements.trf_pools')
                        ->where('space_id', $this->spaceId)
                        ->where('id', $this->poolId)
                        ->update(['owner_ref' => $this->newOwner->key()]);
                }

                return $this->delegate->verify($query, $action, $operationKey);
            }
        };
        $quotas = new QuotaStore();
        $swapHandler = new TarifflerSeatOccupancyHandler($swappingVerifier, new UsageStore($quotas, new AuthorityHeads(), new CommandJournal()), $quotas);
        $swapReceipt = $this->runAcquire($swapHandler, $db, $space, $account, $actor, $pool, $swapHolder, $swapOpKey);
        self::assertSame(CommandResultCode::Rejected, $swapReceipt->resultCode);
        self::assertSame('seat_pool_unavailable', $swapReceipt->resultBody['reason'] ?? null);

        // Restore original owner for remaining assertions.
        $db->table('entitlements.trf_pools')
            ->where('space_id', $space->externalId)
            ->where('id', $pool)
            ->update(['owner_ref' => $account->key()]);

        // Zero-granted pool boundary: granted=0 rejects with seat_capacity_exhausted.
        $zeroPool = $this->seedSeatPool($db, $space, $account, granted: 0, initialActive: 0, createSpace: false);
        $zeroReceipt = $this->runAcquire($handler, $db, $space, $account, $actor, $zeroPool, UuidV7::generate(), UuidV7::generate());
        self::assertSame(CommandResultCode::Rejected, $zeroReceipt->resultCode);
        self::assertSame('seat_capacity_exhausted', $zeroReceipt->resultBody['reason'] ?? null);

        // Introduce counter drift (used=48 while 49 active rows exist) -> new assignments MUST stop.
        $db->table('entitlements.trf_pool_balances')
            ->where('space_id', $space->externalId)
            ->where('pool_id', $pool)
            ->update(['used' => '48']);

        $driftedInspection = $handler->inspectOccupancy($db, $space->externalId, $account, $pool);
        self::assertFalse($driftedInspection['consistent']);
        self::assertSame('48', $driftedInspection['used']);
        self::assertSame(49, $driftedInspection['active_count']);

        $driftOpKey = UuidV7::generate();
        try {
            $this->runAcquire($handler, $db, $space, $account, $actor, $pool, UuidV7::generate(), $driftOpKey);
            self::fail('Expected 503 seat_pool_inconsistent when counter drifts from active allocations.');
        } catch (WireError $error) {
            self::assertSame('seat_pool_inconsistent', $error->errorCode);
            self::assertSame(503, $error->status);
        }

        // Verify zero side effects from aborted drifted attempt.
        self::assertFalse($db->table('entitlements.trf_commands')->where('operation_key', $driftOpKey)->exists());
        self::assertSame(49, $db->table('entitlements.trf_seat_allocations')->where('pool_id', $pool)->whereNull('released_at')->count());
        self::assertSame('48', (string) $db->table('entitlements.trf_pool_balances')->where('pool_id', $pool)->value('used'));

        // Reconcile counter back to 49 -> new assignment now succeeds cleanly.
        $db->table('entitlements.trf_pool_balances')
            ->where('space_id', $space->externalId)
            ->where('pool_id', $pool)
            ->update(['used' => '49']);

        $reconciled = $handler->inspectOccupancy($db, $space->externalId, $account, $pool);
        self::assertTrue($reconciled['consistent']);

        $receipt = $this->runAcquire($handler, $db, $space, $account, $actor, $pool, UuidV7::generate(), $driftOpKey);
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);
        self::assertSame('50', (string) $db->table('entitlements.trf_pool_balances')->where('pool_id', $pool)->value('used'));
    }

    public function test_transaction_abort_before_commit_and_replay_after_commit_including_post_release(): void
    {
        $db = $this->requireDb();
        $space = new Ref('tariffler', 'space', self::SPACE_ID);
        $account = new Ref('flexcrm', 'account', self::ACCOUNT_ID);
        $actor = new Ref('flexcrm', 'service', 'provisioning');
        $pool = $this->seedSeatPool($db, $space, $account, granted: 50, initialActive: 49);

        $handler = $this->makeHandler();
        $holder = UuidV7::generate();
        $opBeforeCommit = UuidV7::generate();

        // 1) Simulate abort BEFORE commit using a temporary BEFORE INSERT trigger on entitlements.trf_movements.
        $db->unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION entitlements.s09_abort_before_commit()
            RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.kind = 'acquire_seat' THEN
                    RAISE EXCEPTION 'simulated_pre_commit_abort';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER s09_abort_before_commit_trg
                BEFORE INSERT ON entitlements.trf_movements
                FOR EACH ROW EXECUTE FUNCTION entitlements.s09_abort_before_commit();
            SQL);

        try {
            try {
                $this->runAcquire($handler, $db, $space, $account, $actor, $pool, $holder, $opBeforeCommit);
                self::fail('Expected simulated_pre_commit_abort exception.');
            } catch (Throwable $error) {
                self::assertStringContainsString('simulated_pre_commit_abort', $error->getMessage());
            }
        } finally {
            $db->unprepared('DROP TRIGGER IF EXISTS s09_abort_before_commit_trg ON entitlements.trf_movements');
            $db->unprepared('DROP FUNCTION IF EXISTS entitlements.s09_abort_before_commit()');
        }

        // Everything must have rolled back cleanly: 0 commands, 49 active allocations, balance.used = 49.
        self::assertFalse($db->table('entitlements.trf_commands')->where('operation_key', $opBeforeCommit)->exists());
        self::assertSame(49, $db->table('entitlements.trf_seat_allocations')->where('pool_id', $pool)->whereNull('released_at')->count());
        self::assertSame('49', (string) $db->table('entitlements.trf_pool_balances')->where('pool_id', $pool)->value('used'));

        // Retry with the exact same operation key after recovery -> succeeds once (replayed = false).
        $committed = $this->runAcquire($handler, $db, $space, $account, $actor, $pool, $holder, $opBeforeCommit);
        self::assertSame(CommandResultCode::Succeeded, $committed->resultCode);
        self::assertFalse($committed->replayed);
        self::assertNotNull($committed->resultRef);
        $seatA = $committed->resultRef;

        // 2) Simulate lost response AFTER commit: replay with same operation key returns exact same receipt (replayed = true).
        $replayed = $this->runAcquire($handler, $db, $space, $account, $actor, $pool, $holder, $opBeforeCommit);
        self::assertSame(CommandResultCode::Succeeded, $replayed->resultCode);
        self::assertTrue($replayed->replayed);
        self::assertSame($seatA, $replayed->resultRef);
        self::assertSame('50', (string) $db->table('entitlements.trf_pool_balances')->where('pool_id', $pool)->value('used'));

        // 3) Different operation key for same already-active holder fails inside TX with 409 and commits 0 journal rows.
        $duplicateOpKey = UuidV7::generate();
        try {
            $this->runAcquire($handler, $db, $space, $account, $actor, $pool, $holder, $duplicateOpKey);
            self::fail('Expected 409 seat_already_allocated for different key on active holder.');
        } catch (WireError $error) {
            self::assertSame('seat_already_allocated', $error->errorCode);
            self::assertSame(409, $error->status);
        }
        self::assertFalse(
            $db->table('entitlements.trf_commands')->where('operation_key', $duplicateOpKey)->exists(),
            'Rejected duplicate acquire must roll back trf_commands cleanly.',
        );

        // 4) Idempotency conflict: same operation key with a different holder returns IdempotencyConflict.
        $conflict = $this->runAcquire($handler, $db, $space, $account, $actor, $pool, UuidV7::generate(), $opBeforeCommit);
        self::assertSame(CommandResultCode::IdempotencyConflict, $conflict->resultCode);

        // 5) Release seatA, then replay the original acquire key opBeforeCommit -> must STILL replay cleanly without 409!
        $releaseReceipt = $this->runRelease($handler, $db, $space, $account, $actor, $pool, $holder, $seatA, UuidV7::generate());
        self::assertSame(CommandResultCode::Succeeded, $releaseReceipt->resultCode);
        self::assertSame('49', (string) $db->table('entitlements.trf_pool_balances')->where('pool_id', $pool)->value('used'));

        $postReleaseReplay = $this->runAcquire($handler, $db, $space, $account, $actor, $pool, $holder, $opBeforeCommit);
        self::assertSame(CommandResultCode::Succeeded, $postReleaseReplay->resultCode);
        self::assertTrue($postReleaseReplay->replayed);
        self::assertSame($seatA, $postReleaseReplay->resultRef);
        self::assertSame('49', (string) $db->table('entitlements.trf_pool_balances')->where('pool_id', $pool)->value('used'));
    }

    public function test_rollback_legacy_seat_occupancy_reads_and_releases_allocation_written_by_new_handler(): void
    {
        $db = $this->requireDb();
        $space = new Ref('tariffler', 'space', self::SPACE_ID);
        $account = new Ref('flexcrm', 'account', self::ACCOUNT_ID);
        $actor = new Ref('flexcrm', 'service', 'provisioning');
        $pool = $this->seedSeatPool($db, $space, $account, granted: 50, initialActive: 49);

        $handler = $this->makeHandler();
        $holder = UuidV7::generate();
        $acquired = $this->runAcquire($handler, $db, $space, $account, $actor, $pool, $holder, UuidV7::generate());
        self::assertSame(CommandResultCode::Succeeded, $acquired->resultCode);
        self::assertNotNull($acquired->resultRef);
        $seatId = $acquired->resultRef;

        // Rollback check: pre-S09 SeatOccupancy reads the same active allocation and can release it cleanly.
        $quotas = new QuotaStore();
        $usage = new UsageStore($quotas, new AuthorityHeads(), new CommandJournal());
        $accountQuery = new AccessQuery($space, $actor, $account, TarifflerSeatOccupancyHandler::METRIC);
        $holderQuery = TarifflerSeatOccupancyHandler::holderQuery($accountQuery, $holder);

        $legacyRef = $handler->legacyReleaseRef($db, $holderQuery, $pool, UuidV7::generate(), UuidV7::generate());
        self::assertSame($seatId, $legacyRef);

        $releaseKey = UuidV7::generate();
        $releaseIdentity = CommandIdentity::fromPayload(
            $space,
            new Ref('flexcrm', 'crm', $account->externalId),
            SeatOccupancy::RELEASE,
            $releaseKey,
            SeatOccupancy::input($holderQuery, $pool, $seatId),
        );
        $this->currentDigest = $releaseIdentity->inputDigest;
        $legacyOccupancy = new SeatOccupancy($usage, $quotas, $this->makeVerifier($db, $account));
        $legacyRelease = $legacyOccupancy->releaseSeat($releaseIdentity, $holderQuery, $pool, $seatId);
        self::assertSame(CommandResultCode::Succeeded, $legacyRelease->resultCode);
        self::assertSame($seatId, $legacyRelease->resultRef);

        $afterRollback = $handler->inspectOccupancy($db, $space->externalId, $account, $pool);
        self::assertTrue($afterRollback['consistent']);
        self::assertSame('49', $afterRollback['used']);
        self::assertSame(49, $afterRollback['active_count']);
        self::assertNotContains($seatId, $afterRollback['active_allocation_ids']);
    }

    public function test_inspect_occupancy_uses_repeatable_read_readonly_snapshot_without_torn_reads(): void
    {
        $db = $this->requireDb();
        $space = new Ref('tariffler', 'space', self::SPACE_ID);
        $account = new Ref('flexcrm', 'account', self::ACCOUNT_ID);
        $actor = new Ref('flexcrm', 'service', 'provisioning');
        $pool = $this->seedSeatPool($db, $space, $account, granted: 50, initialActive: 49);

        $handler = $this->makeHandler();

        // 1) In Tx0, inspectOccupancy() must open a REPEATABLE READ READ ONLY transaction before reading.
        $dispatcher = new Dispatcher();
        $executedSql = [];
        $dispatcher->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$executedSql): void {
            $executedSql[] = $event->sql;
        });
        $db->setEventDispatcher($dispatcher);

        $tx0Snapshot = $handler->inspectOccupancy($db, $space->externalId, $account, $pool);
        self::assertTrue($tx0Snapshot['consistent']);
        self::assertSame('49', $tx0Snapshot['used']);
        self::assertSame(49, $tx0Snapshot['active_count']);
        self::assertNotEmpty($executedSql);
        self::assertSame('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY', $executedSql[0]);

        // 2) Concurrent commit between snapshot establishment and inspectOccupancy() must never produce a torn read.
        $readerPdo = new PDO($this->dsn, $this->dbUser, $this->dbPassword, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $readerPdo->exec('SET search_path TO entitlements, public');
        $readerConn = new PostgresConnection($readerPdo, $this->dbName);

        $readerConn->beginTransaction();
        try {
            $readerConn->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            self::assertSame('repeatable read', (string) $readerConn->scalar("SELECT pg_catalog.current_setting('transaction_isolation')", [], false));
            self::assertSame('on', (string) $readerConn->scalar("SELECT pg_catalog.current_setting('transaction_read_only')", [], false));

            // Commit a 50th seat on the main connection while readerConn holds its REPEATABLE READ READ ONLY snapshot.
            $committed = $this->runAcquire($handler, $db, $space, $account, $actor, $pool, UuidV7::generate(), UuidV7::generate());
            self::assertSame(CommandResultCode::Succeeded, $committed->resultCode);

            // readerConn MUST observe a consistent pre-commit snapshot (49/49, consistent=true) with zero writes.
            $snapshotDuringConcurrentWrite = $handler->inspectOccupancy($readerConn, $space->externalId, $account, $pool);
            self::assertTrue($snapshotDuringConcurrentWrite['owner_matches']);
            self::assertTrue($snapshotDuringConcurrentWrite['consistent']);
            self::assertSame('49', $snapshotDuringConcurrentWrite['used']);
            self::assertSame(49, $snapshotDuringConcurrentWrite['active_count']);
            self::assertSame('1', $snapshotDuringConcurrentWrite['available']);
        } finally {
            $readerConn->commit();
        }

        // After closing the old snapshot, a fresh Tx0 inspectOccupancy() sees the committed 50/50 state.
        $afterCommit = $handler->inspectOccupancy($db, $space->externalId, $account, $pool);
        self::assertTrue($afterCommit['consistent']);
        self::assertSame('50', $afterCommit['used']);
        self::assertSame(50, $afterCommit['active_count']);
        self::assertSame('0', $afterCommit['available']);
    }

    public function test_flex_consumer_seat_quota_repository_and_cp_runtime_legacy_late_release_and_readonly_path(): void
    {
        $db = $this->requireDb();
        $space = new Ref('tariffler', 'space', self::SPACE_ID);
        $account = new Ref('flexcrm', 'account', self::ACCOUNT_ID);
        $pool = $this->seedSeatPool($db, $space, $account, granted: 50, initialActive: 49);

        // Provision least-privilege cp_runtime role and CentralDatabase regclass prerequisites.
        $pdo = $db->getPdo();
        $pdo->exec(<<<'SQL'
            CREATE SCHEMA IF NOT EXISTS provisioning;
            CREATE SCHEMA IF NOT EXISTS identity;
            CREATE SCHEMA IF NOT EXISTS billing;
            CREATE SCHEMA IF NOT EXISTS ai_metering;
            CREATE SCHEMA IF NOT EXISTS cp_integration;
            CREATE SCHEMA IF NOT EXISTS ext;
            CREATE TABLE IF NOT EXISTS entitlements.trf_plan_versions (id uuid PRIMARY KEY);
            CREATE TABLE IF NOT EXISTS entitlements.trf_stream_windows (id uuid PRIMARY KEY);
            CREATE TABLE IF NOT EXISTS entitlements.trf_reservations (id uuid PRIMARY KEY);
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'cp_runtime') THEN
                    CREATE ROLE cp_runtime LOGIN PASSWORD 'cp_runtime_s09_test' NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT;
                ELSE
                    ALTER ROLE cp_runtime WITH LOGIN PASSWORD 'cp_runtime_s09_test' NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT;
                END IF;
            END
            $$;
            GRANT USAGE ON SCHEMA entitlements, provisioning, identity, billing, ai_metering, cp_integration, ext TO cp_runtime;
            GRANT SELECT, INSERT, UPDATE ON ALL TABLES IN SCHEMA entitlements TO cp_runtime;
            SQL);

        $searchPath = 'provisioning, identity, entitlements, billing, ai_metering, cp_integration, ext, pg_temp';
        $cpMainPdo = new PDO($this->dsn, 'cp_runtime', 'cp_runtime_s09_test', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $cpMainPdo->exec("SET search_path TO {$searchPath}");
        $cpMain = new PostgresConnection($cpMainPdo, $this->dbName, '', ['username' => 'cp_runtime']);

        $cpDirectPdo = new PDO($this->dsn, 'cp_runtime', 'cp_runtime_s09_test', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $cpDirectPdo->exec("SET search_path TO {$searchPath}");
        $cpDirect = new PostgresConnection($cpDirectPdo, $this->dbName, '', ['username' => 'cp_runtime']);

        $container = new Application();
        $config = new ConfigRepository([
            'tariffler' => [
                'connection' => 'control_plane',
                'space_id' => self::SPACE_ID,
                'digest_version' => 1,
                'lock_timeout_ms' => 2000,
                'retry' => ['max_attempts' => 3, 'backoff_ms' => 25],
            ],
        ]);
        $container->instance('config', $config);

        $manager = $this->createMock(DatabaseManager::class);
        $manager->method('connection')->willReturnCallback(
            static fn (?string $name = null): PostgresConnection => ($name !== null && str_ends_with($name, '::direct')) ? $cpDirect : $cpMain,
        );
        $container->instance('db', $manager);

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        Config::swap($config);
        DB::swap($manager);

        $authority = new AuthorityContext();
        $verifier = new class ($authority) implements AuthorityVerifier {
            public function __construct(private readonly AuthorityContext $authority) {}

            public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
            {
                $grant = $this->authority->current();
                if ($grant === null) {
                    throw new RuntimeException('Missing AuthorityGrant in AuthorityContext.');
                }
                $evidence = new AuthorityEvidence(
                    authorityRef: new Ref('flexcrm', 'authority', 'global_identity'),
                    streamScopeRef: $query->beneficiary,
                    subjectScopeRef: $query->actor,
                    expectedEpoch: $grant->authorityEpoch,
                    minimumSourceSeq: $grant->sourceSequence,
                    checkedAt: $grant->checkedAt,
                    validUntil: $grant->expiresAt,
                    scope: $action,
                    outcome: EvidenceOutcome::Allow,
                    digest: $grant->digest,
                );

                return new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, [$evidence]);
            }
        };

        $quotas = new QuotaStore();
        $handler = new TarifflerSeatOccupancyHandler($verifier, new UsageStore($quotas, new AuthorityHeads(), new CommandJournal()), $quotas);
        $centralDb = new CentralDatabase($manager);
        $repo = new TarifflerSeatQuotaRepository($centralDb, new SnapshotAuthorityGrants($centralDb, $config), $authority, $handler);
        $deadline = new class implements DeadlineClock {
            public function statementTimeoutMs(): int
            {
                return 2000;
            }
        };

        $holder = UuidV7::generate();
        $firstAcq = $repo->acquire(self::ACCOUNT_ID, 'crm', UuidV7::generate(), UuidV7::generate(), $holder, $deadline);
        self::assertFalse($firstAcq->replayed);
        self::assertIsString($firstAcq->data['allocation_ref'] ?? null);
        $firstSeatId = $firstAcq->data['allocation_ref'];

        // Release via real consumer TarifflerSeatQuotaRepository with allocationRef=null (exercises legacyReleaseRef under cp_runtime).
        $releaseKey1 = UuidV7::generate();
        $firstRelOp = UuidV7::generate();
        $firstRel = $repo->release(self::ACCOUNT_ID, 'crm', $firstRelOp, $releaseKey1, $holder, null, $deadline);
        self::assertFalse($firstRel->replayed);
        self::assertSame($firstSeatId, $firstRel->data['allocation_ref'] ?? null);

        // Sleep 3ms so the new acquisition's acquired_at is strictly after an earlier operation UUID timestamp.
        usleep(3000);
        $staleOpBeforeReacquire = UuidV7::generate();
        usleep(3000);

        // Re-acquire the 50th seat -> brand new allocation ID.
        $secondAcq = $repo->acquire(self::ACCOUNT_ID, 'crm', UuidV7::generate(), UuidV7::generate(), $holder, $deadline);
        self::assertFalse($secondAcq->replayed);
        self::assertIsString($secondAcq->data['allocation_ref'] ?? null);
        self::assertNotSame($firstSeatId, $secondAcq->data['allocation_ref']);
        $secondSeatId = $secondAcq->data['allocation_ref'];

        // Late release via legacyReleaseRef with replayed key resolves to $firstSeatId and leaves $secondSeatId active.
        $lateReplay = $repo->release(self::ACCOUNT_ID, 'crm', $firstRelOp, $releaseKey1, $holder, null, $deadline);
        self::assertTrue($lateReplay->replayed);
        self::assertSame($firstSeatId, $lateReplay->data['allocation_ref'] ?? null);

        // Late release via legacyReleaseRef with a fresh key and pre-reacquire operation UUID fails closed (404) without touching $secondSeatId.
        try {
            $repo->release(self::ACCOUNT_ID, 'crm', $staleOpBeforeReacquire, UuidV7::generate(), $holder, null, $deadline);
            self::fail('Expected 404 allocation_not_found for stale legacy release predating the new acquisition.');
        } catch (WireError $error) {
            self::assertSame('allocation_not_found', $error->errorCode);
            self::assertSame(404, $error->status);
        }

        // Real Flex read-only path under cp_runtime (pool() + inspectOccupancy() x2): 0 mutations, $secondSeatId still active.
        $allocBefore = $cpMain->table('entitlements.trf_seat_allocations')->where('pool_id', $pool)->count();
        $moveBefore = $cpMain->table('entitlements.trf_movements')->where('pool_id', $pool)->count();
        $cmdBefore = $cpMain->table('entitlements.trf_commands')->where('space_id', $space->externalId)->count();

        $resolvedPool = TarifflerSeatOccupancyHandler::pool($cpMain, self::SPACE_ID, $account, TarifflerSeatOccupancyHandler::METRIC, PoolMode::Seats);
        self::assertSame($pool, $resolvedPool);
        $read1 = $handler->inspectOccupancy($cpMain, self::SPACE_ID, $account, $resolvedPool);
        $read2 = $handler->inspectOccupancy($cpMain, self::SPACE_ID, $account, $resolvedPool);
        self::assertSame($read1, $read2);
        self::assertTrue($read1['consistent']);
        self::assertSame('50', $read1['used']);
        self::assertSame(50, $read1['active_count']);
        self::assertContains($secondSeatId, $read1['active_allocation_ids']);
        self::assertNotContains($firstSeatId, $read1['active_allocation_ids']);

        self::assertSame($allocBefore, $cpMain->table('entitlements.trf_seat_allocations')->where('pool_id', $pool)->count());
        self::assertSame($moveBefore, $cpMain->table('entitlements.trf_movements')->where('pool_id', $pool)->count());
        self::assertSame($cmdBefore, $cpMain->table('entitlements.trf_commands')->where('space_id', $space->externalId)->count());
    }

    /**
     * @param  list<callable(): array<string, mixed>>  $workers
     * @return list<array<string, mixed>>
     */
    private function raceTwoConnections(array $workers): array
    {
        if (!function_exists('pcntl_fork')) {
            self::fail('pcntl extension is required for two-connection barrier concurrency test.');
        }

        // Disconnect parent PDOs before forking so children open independent PG connections.
        $this->db = null;
        $this->directDb = null;

        $sockets = [];
        $pids = [];
        foreach ($workers as $worker) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($pair === false) {
                throw new RuntimeException('Failed to create IPC socket pair.');
            }
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('pcntl_fork failed.');
            }
            if ($pid === 0) {
                fclose($pair[0]);
                foreach ($sockets as $inherited) {
                    fclose($inherited);
                }
                try {
                    // Connect BEFORE waiting on the barrier so both children hit lockPools() simultaneously.
                    $this->connectAndBindFacades();
                    fwrite($pair[1], 'R');
                    if (fread($pair[1], 1) !== '1') {
                        throw new RuntimeException('Start barrier closed.');
                    }
                    $payload = $worker();
                } catch (Throwable $error) {
                    $payload = ['code' => 'error', 'reason' => $error->getMessage()];
                }
                fwrite($pair[1], json_encode($payload, JSON_THROW_ON_ERROR));
                fclose($pair[1]);
                $childPid = getmypid();
                if (is_int($childPid)) {
                    posix_kill($childPid, SIGKILL);
                }
                exit(1);
            }
            fclose($pair[1]);
            $sockets[] = $pair[0];
            $pids[] = $pid;
        }

        // Wait until every worker has established its PostgreSQL connection before releasing the barrier.
        foreach ($sockets as $socket) {
            if (fread($socket, 1) !== 'R') {
                throw new RuntimeException('Worker failed before reaching start barrier.');
            }
        }
        foreach ($sockets as $socket) {
            fwrite($socket, '1');
        }

        $results = [];
        foreach ($sockets as $index => $socket) {
            $raw = stream_get_contents($socket);
            fclose($socket);
            pcntl_waitpid($pids[$index], $status);
            if (!is_string($raw) || $raw === '') {
                throw new RuntimeException('Worker process exited without output.');
            }
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            $results[] = $decoded;
        }

        $this->connectAndBindFacades();

        return $results;
    }

    /** @return array{holder: string, op_key: string, code: string, reason: ?string, ref: ?string} */
    private function workerAcquire(
        Ref $space,
        Ref $account,
        Ref $actor,
        string $pool,
        string $holder,
        string $operationKey,
    ): array {
        $db = $this->requireDb();
        $handler = $this->makeHandler();
        $receipt = $this->runAcquire($handler, $db, $space, $account, $actor, $pool, $holder, $operationKey);

        return [
            'holder' => $holder,
            'op_key' => $operationKey,
            'code' => $receipt->resultCode->value,
            'reason' => is_string($receipt->resultBody['reason'] ?? null) ? $receipt->resultBody['reason'] : null,
            'ref' => $receipt->resultRef,
        ];
    }

    private function runAcquire(
        TarifflerSeatOccupancyHandler $handler,
        PostgresConnection $db,
        Ref $space,
        Ref $account,
        Ref $actor,
        string $pool,
        string $holder,
        string $operationKey,
    ): CommandReceipt {
        $accountQuery = new AccessQuery($space, $actor, $account, TarifflerSeatOccupancyHandler::METRIC);
        $holderQuery = TarifflerSeatOccupancyHandler::holderQuery($accountQuery, $holder);
        $identity = CommandIdentity::fromPayload(
            $space,
            new Ref('flexcrm', 'crm', $account->externalId),
            SeatOccupancy::ACQUIRE,
            $operationKey,
            SeatOccupancy::input($holderQuery, $pool),
        );
        $this->currentDigest = $identity->inputDigest;

        return $handler->change($db, $identity, $accountQuery, $holderQuery, $pool, null);
    }

    private function runRelease(
        TarifflerSeatOccupancyHandler $handler,
        PostgresConnection $db,
        Ref $space,
        Ref $account,
        Ref $actor,
        string $pool,
        string $holder,
        string $allocationId,
        string $operationKey,
    ): CommandReceipt {
        $accountQuery = new AccessQuery($space, $actor, $account, TarifflerSeatOccupancyHandler::METRIC);
        $holderQuery = TarifflerSeatOccupancyHandler::holderQuery($accountQuery, $holder);
        $identity = CommandIdentity::fromPayload(
            $space,
            new Ref('flexcrm', 'crm', $account->externalId),
            SeatOccupancy::RELEASE,
            $operationKey,
            SeatOccupancy::input($holderQuery, $pool, $allocationId),
        );
        $this->currentDigest = $identity->inputDigest;

        return $handler->change($db, $identity, $accountQuery, $holderQuery, $pool, $allocationId);
    }

    private function makeHandler(): TarifflerSeatOccupancyHandler
    {
        $db = $this->requireDb();
        $quotas = new QuotaStore();
        $usage = new UsageStore($quotas, new AuthorityHeads(), new CommandJournal());

        return new TarifflerSeatOccupancyHandler($this->makeVerifier($db), $usage, $quotas);
    }

    private function makeVerifier(PostgresConnection $db, ?Ref $streamOverride = null): AuthorityVerifier
    {
        $digestReader = fn (): string => $this->currentDigest;

        return new class ($db, $digestReader, $streamOverride) implements AuthorityVerifier {
            /** @param \Closure(): string $digestReader */
            public function __construct(
                private readonly PostgresConnection $db,
                private readonly \Closure $digestReader,
                private readonly ?Ref $streamOverride,
            ) {}

            public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
            {
                $now = CommandJournal::now($this->db);
                $authority = new Ref('flexcrm', 'authority', 'global_identity');
                $stream = $this->streamOverride ?? $query->beneficiary;
                $evidence = new AuthorityEvidence(
                    authorityRef: $authority,
                    streamScopeRef: $stream,
                    subjectScopeRef: $query->actor,
                    expectedEpoch: 1,
                    minimumSourceSeq: 1,
                    checkedAt: $now,
                    validUntil: $now->modify('+45 seconds'),
                    scope: $action,
                    outcome: EvidenceOutcome::Allow,
                    digest: ($this->digestReader)(),
                );

                return new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, [$evidence]);
            }
        };
    }

    private function seedSeatPool(
        PostgresConnection $db,
        Ref $space,
        Ref $account,
        int $granted,
        int $initialActive,
        bool $createSpace = true,
    ): string {
        $meterId = UuidV7::generate();
        $poolId = UuidV7::generate();
        $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');

        if ($createSpace) {
            $db->table('entitlements.trf_spaces')->insert([
                'id' => $space->externalId,
                'seller_namespace' => 'flexcrm',
                'seller_type' => 'seller',
                'seller_external_id' => 'default',
                'environment' => 'test',
                'namespace' => 'flexcrm',
                'space_key' => 'flex-s09-'.substr(UuidV7::generate(), 0, 8),
                'policy_epoch' => 1,
            ]);

            $authority = new Ref('flexcrm', 'authority', 'global_identity');
            $actorRef = new Ref('flexcrm', 'service', 'provisioning');
            $db->table('entitlements.trf_authority_heads')->insert([
                [
                    'space_id' => $space->externalId,
                    'authority_ref' => $authority->key(),
                    'stream_scope_ref' => $account->key(),
                    'head_kind' => AuthorityHeadKind::Stream->value,
                    'scope_key' => '*',
                    'epoch' => 1,
                    'observed_through' => 1,
                    'blocked' => false,
                    'stream_gap' => false,
                    'proof_policy_version' => '1',
                ],
                [
                    'space_id' => $space->externalId,
                    'authority_ref' => $authority->key(),
                    'stream_scope_ref' => $account->key(),
                    'head_kind' => AuthorityHeadKind::Subject->value,
                    'scope_key' => $actorRef->key(),
                    'epoch' => 1,
                    'observed_through' => 1,
                    'blocked' => false,
                    'stream_gap' => false,
                    'proof_policy_version' => '1',
                ],
            ]);
        }

        $existingMeterId = $db->table('entitlements.trf_meters')
            ->where('space_id', $space->externalId)
            ->where('meter_key', TarifflerSeatOccupancyHandler::METRIC)
            ->value('id');
        if (is_string($existingMeterId) && $existingMeterId !== '') {
            $meterId = $existingMeterId;
        } else {
            $db->table('entitlements.trf_meters')->insert([
                'space_id' => $space->externalId,
                'id' => $meterId,
                'meter_key' => TarifflerSeatOccupancyHandler::METRIC,
                'version' => '1',
                'unit' => 'seat',
                'scale' => 0,
                'aggregation' => 'seat_occupancy',
                'dimension_schema' => '{}',
                'handler_id' => 'flexcrm.seats',
                'handler_version' => '1',
                'digest' => hash('sha256', 'meter:'.$meterId),
            ]);
        }

        $db->table('entitlements.trf_pools')->insert([
            'space_id' => $space->externalId,
            'id' => $poolId,
            'pool_key' => 'pool:'.$poolId,
            'owner_ref' => $account->key(),
            'meter_id' => $meterId,
            'mode' => PoolMode::Seats->value,
            'calendar_ref' => (new Ref('flexcrm', 'calendar', 'utc'))->key(),
            'calendar_version' => '1',
            'calendar_rules' => '{}',
        ]);

        $db->table('entitlements.trf_pool_balances')->insert([
            'space_id' => $space->externalId,
            'pool_id' => $poolId,
            'meter_id' => $meterId,
            'mode' => PoolMode::Seats->value,
            'granted' => (string) $granted,
            'held' => '0',
            'used' => (string) $initialActive,
            'expired' => '0',
        ]);

        $sourceRef = (new Ref('flexcrm', 'crm', $account->externalId))->key();
        for ($i = 0; $i < $initialActive; ++$i) {
            $seatId = UuidV7::generate();
            $memberRef = (new Ref('flexcrm', 'identity', UuidV7::generate()))->key();
            $db->table('entitlements.trf_seat_allocations')->insert([
                'space_id' => $space->externalId,
                'id' => $seatId,
                'pool_id' => $poolId,
                'member_ref' => $memberRef,
                'acquired_at' => $now,
                'acquire_key' => 'seed-'.$i.'-'.UuidV7::generate(),
            ]);
            $db->table('entitlements.trf_movements')->insert([
                'space_id' => $space->externalId,
                'effect_key' => CanonicalJson::commandDigest([SeatOccupancy::ACQUIRE, $seatId]),
                'kind' => SeatOccupancy::ACQUIRE,
                'source_ref' => $sourceRef,
                'pool_id' => $poolId,
                'seat_id' => $seatId,
                'delta_used' => 1,
                'effective_at' => $now,
            ]);
        }

        return $poolId;
    }

    private function bootstrapEntitlementsSchema(): void
    {
        $pdo = $this->requireDb()->getPdo();
        $pdo->exec('DROP SCHEMA IF EXISTS entitlements CASCADE');
        $pdo->exec('CREATE SCHEMA entitlements');
        $pdo->exec('SET search_path TO entitlements, public');
        $pdo->exec(<<<'SQL'
            CREATE TABLE entitlements.trf_spaces (
                id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
                seller_namespace text NOT NULL,
                seller_type text NOT NULL,
                seller_external_id text NOT NULL,
                environment text NOT NULL,
                namespace text NOT NULL,
                space_key text NOT NULL,
                policy_epoch bigint NOT NULL DEFAULT 0 CHECK (policy_epoch >= 0),
                last_policy_recorded_at timestamptz(6),
                UNIQUE (seller_namespace, seller_type, seller_external_id, environment, namespace, space_key)
            );

            CREATE FUNCTION entitlements.trf_ref_key(ref_value jsonb) RETURNS text
                LANGUAGE sql IMMUTABLE STRICT
                SET search_path = pg_catalog, pg_temp
                RETURN CASE WHEN jsonb_typeof(ref_value -> 'namespace') = 'string' AND ref_value ->> 'namespace' <> ''
                    AND jsonb_typeof(ref_value -> 'type') = 'string' AND ref_value ->> 'type' <> ''
                    AND jsonb_typeof(ref_value -> 'external_id') = 'string' AND ref_value ->> 'external_id' <> ''
                    THEN jsonb_object(
                        ARRAY['namespace', 'type', 'external_id'],
                        ARRAY[ref_value ->> 'namespace', ref_value ->> 'type', ref_value ->> 'external_id']
                    )::text
                END;

            CREATE TABLE entitlements.trf_commands (
                space_id uuid NOT NULL REFERENCES entitlements.trf_spaces (id) ON DELETE RESTRICT,
                source_ref jsonb NOT NULL,
                source_key text GENERATED ALWAYS AS (entitlements.trf_ref_key(source_ref)) STORED,
                command_kind text NOT NULL,
                operation_key text NOT NULL,
                input_digest text NOT NULL,
                digest_version integer NOT NULL DEFAULT 1,
                result_code text NOT NULL CHECK (result_code IN ('succeeded', 'rejected', 'idempotency_conflict', 'busy')),
                result_ref text,
                result_body jsonb NOT NULL DEFAULT '{}',
                recorded_at timestamptz NOT NULL,
                policy_epoch bigint CHECK (policy_epoch > 0),
                PRIMARY KEY (space_id, source_key, command_kind, operation_key)
            );

            CREATE TABLE entitlements.trf_authority_heads (
                space_id uuid NOT NULL REFERENCES entitlements.trf_spaces (id) ON DELETE RESTRICT,
                authority_ref jsonb NOT NULL,
                stream_scope_ref jsonb NOT NULL,
                authority_key text GENERATED ALWAYS AS (entitlements.trf_ref_key(authority_ref)) STORED,
                stream_scope_key text GENERATED ALWAYS AS (entitlements.trf_ref_key(stream_scope_ref)) STORED,
                head_kind text NOT NULL CHECK (head_kind IN ('stream', 'subject')),
                scope_key text NOT NULL,
                epoch bigint NOT NULL CHECK (epoch >= 0),
                observed_through bigint NOT NULL CHECK (observed_through >= 0),
                stream_gap boolean NOT NULL,
                blocked boolean NOT NULL,
                proof_policy_version text NOT NULL,
                PRIMARY KEY (space_id, authority_key, stream_scope_key, head_kind, scope_key)
            );

            CREATE TABLE entitlements.trf_meters (
                space_id uuid NOT NULL REFERENCES entitlements.trf_spaces(id),
                id uuid NOT NULL,
                meter_key text NOT NULL,
                version text NOT NULL,
                unit text NOT NULL,
                scale integer NOT NULL CHECK (scale BETWEEN 0 AND 38),
                aggregation text NOT NULL CHECK (aggregation IN ('additive', 'seat_occupancy', 'storage_gauge')),
                dimension_schema jsonb NOT NULL,
                handler_id text NOT NULL,
                handler_version text NOT NULL,
                digest text NOT NULL,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, meter_key, version),
                UNIQUE (space_id, id, unit)
            );

            CREATE TABLE entitlements.trf_pools (
                space_id uuid NOT NULL REFERENCES entitlements.trf_spaces(id),
                id uuid NOT NULL,
                pool_key text NOT NULL,
                owner_ref jsonb NOT NULL,
                meter_id uuid NOT NULL,
                mode text NOT NULL CHECK (mode IN ('finite_grants', 'unlimited', 'seats', 'capacity')),
                calendar_ref jsonb NOT NULL,
                calendar_version text NOT NULL,
                calendar_rules jsonb NOT NULL,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, pool_key),
                UNIQUE (space_id, id, meter_id),
                UNIQUE (space_id, id, meter_id, mode),
                FOREIGN KEY (space_id, meter_id) REFERENCES entitlements.trf_meters(space_id, id)
            );

            CREATE TABLE entitlements.trf_pool_balances (
                space_id uuid NOT NULL REFERENCES entitlements.trf_spaces(id),
                pool_id uuid NOT NULL,
                meter_id uuid NOT NULL,
                mode text NOT NULL,
                granted numeric(38,0),
                held numeric(38,0) NOT NULL DEFAULT 0 CHECK (held >= 0),
                used numeric(38,0) NOT NULL DEFAULT 0 CHECK (used >= 0),
                expired numeric(38,0) NOT NULL DEFAULT 0 CHECK (expired >= 0),
                frozen numeric(38,0) NOT NULL DEFAULT 0 CHECK (frozen >= 0),
                PRIMARY KEY (space_id, pool_id),
                FOREIGN KEY (space_id, pool_id, meter_id, mode) REFERENCES entitlements.trf_pools(space_id, id, meter_id, mode),
                CHECK (
                    (mode = 'unlimited' AND granted IS NULL AND expired = 0 AND frozen = 0)
                    OR (mode = 'finite_grants' AND granted IS NOT NULL AND granted >= held + used + expired + frozen)
                    OR (mode IN ('seats', 'capacity') AND granted IS NOT NULL AND expired = 0 AND frozen = 0 AND granted >= held + used)
                )
            );

            CREATE TABLE entitlements.trf_seat_allocations (
                space_id uuid NOT NULL,
                id uuid NOT NULL,
                pool_id uuid NOT NULL,
                member_ref jsonb NOT NULL,
                acquired_at timestamptz NOT NULL,
                released_at timestamptz,
                acquire_key text NOT NULL CHECK (acquire_key <> ''),
                release_key text CHECK (release_key <> ''),
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, pool_id, id),
                FOREIGN KEY (space_id, pool_id) REFERENCES entitlements.trf_pool_balances(space_id, pool_id),
                CHECK ((released_at IS NULL) = (release_key IS NULL)),
                CHECK (released_at >= acquired_at)
            );

            CREATE UNIQUE INDEX trf_seat_active_member ON entitlements.trf_seat_allocations(space_id, pool_id, member_ref)
                WHERE released_at IS NULL;

            CREATE TABLE entitlements.trf_movements (
                space_id uuid NOT NULL REFERENCES entitlements.trf_spaces(id),
                effect_key text NOT NULL,
                kind text NOT NULL,
                source_ref jsonb NOT NULL,
                pool_id uuid,
                grant_id uuid,
                seat_id uuid,
                delta_used numeric(38,0) NOT NULL DEFAULT 0,
                effective_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                posted_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (space_id, effect_key),
                FOREIGN KEY (space_id, pool_id) REFERENCES entitlements.trf_pool_balances(space_id, pool_id),
                FOREIGN KEY (space_id, pool_id, seat_id) REFERENCES entitlements.trf_seat_allocations(space_id, pool_id, id),
                CHECK (seat_id IS NULL OR (pool_id IS NOT NULL AND grant_id IS NULL))
            );

            CREATE FUNCTION entitlements.trf_movements_append_only() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, entitlements, pg_temp AS $$
            BEGIN
                RAISE EXCEPTION 'Tariffler movements are append-only' USING ERRCODE = '55000';
            END
            $$;

            CREATE TRIGGER trf_movements_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON entitlements.trf_movements
                FOR EACH STATEMENT EXECUTE FUNCTION entitlements.trf_movements_append_only();
            SQL);
    }

    private function connectAndBindFacades(): void
    {
        $pdoMain = new PDO($this->dsn, $this->dbUser, $this->dbPassword, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdoMain->exec('SET search_path TO entitlements, public');
        $this->db = new PostgresConnection($pdoMain, $this->dbName);

        $pdoDirect = new PDO($this->dsn, $this->dbUser, $this->dbPassword, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdoDirect->exec('SET search_path TO entitlements, public');
        $this->directDb = new PostgresConnection($pdoDirect, $this->dbName);

        $container = new Application();
        $config = new ConfigRepository([
            'tariffler' => [
                'connection' => self::CONNECTION_NAME,
                'digest_version' => 1,
                'lock_timeout_ms' => 2000,
                'retry' => [
                    'max_attempts' => 3,
                    'backoff_ms' => 25,
                ],
            ],
        ]);
        $container->instance('config', $config);

        $mainConn = $this->db;
        $directConn = $this->directDb;
        $dbManager = new class ($mainConn, $directConn) {
            public function __construct(
                private readonly PostgresConnection $main,
                private readonly PostgresConnection $direct,
            ) {}

            public function connection(?string $name = null): PostgresConnection
            {
                if ($name !== null && str_ends_with($name, '::direct')) {
                    return $this->direct;
                }

                return $this->main;
            }
        };
        $container->instance('db', $dbManager);

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        Config::swap($config);
        DB::swap($dbManager);
    }

    private function deadlocks(PostgresConnection $db): string
    {
        $db->selectOne('SELECT pg_catalog.pg_stat_clear_snapshot()', [], false);

        return (string) $db->scalar(
            'SELECT deadlocks FROM pg_catalog.pg_stat_database WHERE datname = pg_catalog.current_database()',
            [],
            false,
        );
    }

    private function requireDb(): PostgresConnection
    {
        if ($this->db === null) {
            throw new RuntimeException('Database connection is not initialized.');
        }

        return $this->db;
    }
}
