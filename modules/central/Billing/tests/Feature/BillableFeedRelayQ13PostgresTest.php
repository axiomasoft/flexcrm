<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Feature;

use Billium\Contracts\Contracts\Codec;
use Billium\Contracts\Data\Envelopes\MetricVersion;
use Billium\Contracts\Data\Envelopes\UsageFactV2;
use Billium\Contracts\Exceptions\ProblemException;
use Billium\Core\Configuration\BilliumOptions;
use Billium\Core\Contracts\Runner\TransactionContext;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Database\RlsSessionContext;
use Billium\Core\Internal\Runner\DatabaseOperationRunner;
use Billium\Platform\Contracts\Installation\RootAdmission;
use Billium\Platform\Internal\Idempotency\DatabaseIdempotencyStore;
use Billium\Usage\Contracts\UsageAttribution;
use Billium\Usage\Data\AttributionSnapshot;
use Billium\Usage\Internal\DatabaseUsage;
use Billium\Usage\Internal\UnresolvedAttribution;
use DateTimeImmutable;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Contracts\UsageRelay;
use FlexCrm\Modules\Billing\Domain\UsageFactV2Mapper;
use FlexCrm\Modules\Billing\Infrastructure\SaasBillingServiceProvider;
use FlexCrm\Modules\Billing\Infrastructure\Usage\BillableFeedRelayAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Usage\BilliumUsageFactV2Ingester;
use FlexCrm\Modules\Entitlements\Contracts\BillableWindowClosure;
use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsServiceProvider;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmDeliveryEvidence;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmFeedScopeAuthorizer;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigContract;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\PostgresConnection;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Contracts\BillableFeedV2;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Contracts\FeedAccessDenied;
use Tariffler\Quotas\Contracts\FeedScopeAuthorizer;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\FeedBoundary;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Delivery\DatabaseBillableFeed;
use Tariffler\Quotas\Delivery\DatabaseDeliveryEvidence;
use Tariffler\Quotas\Delivery\DeliveryDigest;
use Tariffler\Quotas\Delivery\SealWindow;
use Tariffler\Quotas\Enums\FeedPositionStatus;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageStore;
use Throwable;

/**
 * Q13 live PostgreSQL 19 integration tests (Z8 / E5.1):
 * - Single-writer owner-side trf_delivery_receipts with REVOKE UPDATE on trf_outbox (42501 verified)
 * - Lost Billium response before owner acknowledge -> exact replay d1 gives 1 Billium fact & 1 receipt
 * - Digest conflict d2 quarantined with reason while independent window continues
 * - Revision 2 waits for revision 1 before Billium ingest and at acknowledge()
 * - Pre-commit interruption rollback leaves zero receipts and retries cleanly
 * - Foreign scope rejected and legacy ACK rollback guarded until V2 writer is stopped
 */
#[Group('postgres')]
final class BillableFeedRelayQ13PostgresTest extends TestCase
{
    private const string SPACE_UUID = '01940000-0000-7000-8000-000000000131';

    private const string WINDOW_A = '01940000-0000-7000-8000-000000000132';

    private const string WINDOW_B = '01940000-0000-7000-8000-000000000133';

    private const string WINDOW_C = '01940000-0000-7000-8000-000000000134';

    private const string WINDOW_SEC = '01940000-0000-7000-8000-000000000135';

    private const string BILLIUM_TEST_SPEC = '2026-12';

    private const string SELLER = 'seller-q13';

    private const string INSTALLATION = 'install-q13-primary';

    private const string FOREIGN_INSTALLATION = 'install-q13-foreign';

    private const string SOURCE = 'tariffler';

    private const string SEARCH_PATH = 'provisioning, identity, entitlements, billing, ai_metering, integration, ext, pg_temp';

    private ?PostgresConnection $workerDb = null;

    private ?PostgresConnection $billingDb = null;

    private ?PostgresConnection $directDb = null;

    private ?PostgresConnection $ownerDb = null;

    private ?Container $previousContainer = null;

    private DateTimeImmutable $startsAt;

    private DateTimeImmutable $endsAt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startsAt = new DateTimeImmutable('2026-10-01T00:00:00.000000Z');
        $this->endsAt = new DateTimeImmutable('2026-11-01T00:00:00.000000Z');
        $this->previousContainer = Container::getInstance();
        $this->bootEnvironment();
        $this->seedSpace();
        $this->revokeLegacyOutboxUpdate();
    }

    protected function tearDown(): void
    {
        try {
            $this->ownerDb?->statement('GRANT UPDATE (ack_digest, ack_receipt, ack_conflicted) ON entitlements.trf_outbox TO cp_worker');
        } catch (Throwable) {
            // ignore cleanup grant errors
        }
        foreach ([$this->workerDb, $this->billingDb, $this->directDb, $this->ownerDb] as $conn) {
            if ($conn !== null) {
                try {
                    while ($conn->transactionLevel() > 0) {
                        $conn->rollBack();
                    }
                } catch (Throwable) {
                    // ignore cleanup rollback errors
                }
            }
        }
        $this->workerDb = null;
        $this->billingDb = null;
        $this->directDb = null;
        $this->ownerDb = null;
        if ($this->previousContainer !== null) {
            Container::setInstance($this->previousContainer);
        }
        Facade::clearResolvedInstances();
        parent::tearDown();
    }

    public function test_z8_e51_lost_ack_replay_conflict_quarantine_and_independent_window(): void
    {
        $caller = $this->primaryCaller();
        $metricDigest = $this->registerMetric($caller);
        $app = $this->bootDiApp($caller);
        $feed = $app->make(BillableFeedV2::class);
        self::assertInstanceOf(DatabaseBillableFeed::class, $feed);
        self::assertSame($feed, $app->make(BillableFeed::class));
        self::assertInstanceOf(FlexCrmFeedScopeAuthorizer::class, $app->make(FeedScopeAuthorizer::class));
        self::assertInstanceOf(FlexCrmDeliveryEvidence::class, $app->make(DeliveryEvidence::class));
        self::assertNull((new ReflectionProperty($feed, 'evidence'))->getValue($feed), 'Default v2 DI must read trf_delivery_receipts, not FlexCrmDeliveryEvidence.');
        $adapter = $this->resolveRelay($app);
        $scope = $this->primaryScope($caller);

        $this->seedWindow(self::WINDOW_A, 'M_A', '2026-10');
        $l1 = $this->seedBilliumOutboxLine(self::WINDOW_A, '1', 'fact-z8-a1', '1', '12525', null, $metricDigest);
        $this->setOutThrough(self::WINDOW_A, '1');

        $this->seedWindow(self::WINDOW_B, 'M_B', '2026-10');
        $b1 = $this->seedBilliumOutboxLine(self::WINDOW_B, '1', 'fact-z8-b1', '1', '5000', null, $metricDigest);
        $this->setOutThrough(self::WINDOW_B, '1');

        // Confirm legacy direct UPDATE on entitlements.trf_outbox is denied at the DB privilege boundary (42501).
        $this->assertSqlState('42501', function () use ($l1): void {
            $this->workerDb()->table('entitlements.trf_outbox')
                ->where('id', $l1['outbox_id'])
                ->update(['ack_digest' => $l1['digest'], 'ack_receipt' => 'forbidden-legacy-ack']);
        });

        $winA = $adapter->window(self::SPACE_UUID, self::WINDOW_A);
        $lineA = $adapter->poll($winA, '0')[0]['line'];
        self::assertInstanceOf(BillableLine::class, $lineA);

        // Document the pinned .private-vendor/billium gap: UsageFactV2Mapper::SPEC ('2027-01') requires a newer billium-php pin.
        try {
            Codec::forRevision(UsageFactV2Mapper::SPEC);
            self::fail('Expected pinned billium-php 535a5b2 to reject 2027-01.');
        } catch (ProblemException $e) {
            self::assertStringContainsString("unsupported spec revision '2027-01'", $e->getMessage());
        }

        // E5.1/lost-ack & Z8: submit to real Billium (pinned 2026-12 DatabaseUsage::submitUsageFact -> billing.billium_usage_fact),
        // then simulate lost response BEFORE owner acknowledge().
        $receipt1 = $this->submitToRealBillium($caller, $lineA, $metricDigest, null);
        self::assertSame(1, $this->billiumFactCount($caller, 'fact-z8-a1'));
        self::assertSame(0, $this->receiptCount(self::WINDOW_A));
        self::assertSame('0', $adapter->position($winA));

        // Replay exact bytes (digest d1): real Billium returns the SAME receipt with still 1 fact, then owner ACK commits once.
        $receiptReplay = $this->submitToRealBillium($caller, $lineA, $metricDigest, null);
        self::assertSame($receipt1, $receiptReplay);
        self::assertSame(1, $this->billiumFactCount($caller, 'fact-z8-a1'));

        $adapter->acknowledge($winA, $lineA, $receiptReplay);
        self::assertSame(1, $this->receiptCount(self::WINDOW_A));
        self::assertSame('1', $adapter->position($winA));
        self::assertNull($this->workerDb()->table('entitlements.trf_outbox')->where('id', $l1['outbox_id'])->value('ack_receipt'));

        // Exact retry of acknowledge() is idempotent (Replayed), still 1 receipt and 1 Billium fact.
        $adapter->acknowledge($winA, $lineA, $receipt1);
        self::assertSame(1, $this->receiptCount(self::WINDOW_A));
        self::assertSame(1, $this->billiumFactCount($caller, 'fact-z8-a1'));

        // Calling adapter->ingest() after owner receipt is committed returns the existing committed receipt directly (no Billium call).
        self::assertSame($receipt1, $adapter->ingest($winA, $lineA));
        self::assertSame(1, $this->billiumFactCount($caller, 'fact-z8-a1'));

        // Immutability triggers on trf_delivery_receipts forbid mutating original receipt or deleting/truncating (55000).
        $this->assertSqlState('55000', function () use ($l1): void {
            $this->ownerDb()->table('entitlements.trf_delivery_receipts')
                ->where('outbox_id', $l1['outbox_id'])
                ->update(['receipt_ref' => 'tampered-receipt']);
        });
        $this->assertSqlState('55000', function () use ($l1): void {
            $this->ownerDb()->table('entitlements.trf_delivery_receipts')
                ->where('outbox_id', $l1['outbox_id'])
                ->delete();
        });

        // Z8 & E5.1/conflict: tampered payload fails before Billium; different digest d2 quarantines Window A.
        $tamperedDigest = str_repeat('b', 64);
        $tamperedLine = new BillableLine(
            $lineA->spaceId, $lineA->outboxId, $lineA->windowId, $lineA->outSeq, $lineA->lineKey,
            $lineA->source, $lineA->factId, $lineA->exportRevision, $lineA->mappingRef, $lineA->quantity,
            $lineA->payload, $tamperedDigest,
        );
        try {
            $adapter->ingest($winA, $tamperedLine);
            self::fail('Tampered digest must be rejected before Billium ingest.');
        } catch (LogicException) {
            // expected
        }
        self::assertSame(1, $this->billiumFactCount($caller, 'fact-z8-a1'));

        try {
            $adapter->acknowledge($winA, $tamperedLine, 'rcpt-conflict-d2');
            self::fail('Conflicting digest d2 must throw and quarantine line.');
        } catch (LogicException $e) {
            self::assertStringContainsString('delivery_digest_conflict', $e->getMessage());
        }
        $quarantined = $this->workerDb()->table('entitlements.trf_delivery_receipts')
            ->where('outbox_id', $l1['outbox_id'])->sole();
        self::assertTrue((bool) $quarantined->conflicted);
        self::assertSame($l1['digest'], (string) $quarantined->committed_digest);
        self::assertSame($receipt1, (string) $quarantined->receipt_ref);
        self::assertSame($tamperedDigest, (string) $quarantined->conflict_digest);
        self::assertNotNull($quarantined->conflict_reason);

        // Quarantined Window A blocks position(), closure(), and re-ingest().
        try {
            $adapter->position($winA);
            self::fail('Quarantined Window A must fail position().');
        } catch (LogicException $e) {
            self::assertSame('Tariffler has conflicting delivery evidence.', $e->getMessage());
        }
        $posA = $feed->position($scope, new FeedBoundary($winA, $scope->digest(), $winA->outThrough, $winA->generation, $winA->status));
        self::assertSame(FeedPositionStatus::Conflict, $posA->status);
        self::assertTrue($posA->blocksSeal);

        // Quarantined line is also rejected by adapter->ingest() before any remote call.
        try {
            $adapter->ingest($winA, $lineA);
            self::fail('Quarantined line must be rejected before Billium ingest.');
        } catch (LogicException $e) {
            self::assertStringContainsString('conflicting delivery evidence', $e->getMessage());
        }

        // Independent Window B continues unaffected (full Billium commit + owner acknowledge + position=1).
        $winB = $adapter->window(self::SPACE_UUID, self::WINDOW_B);
        $lineB = $adapter->poll($winB, '0')[0]['line'];
        self::assertInstanceOf(BillableLine::class, $lineB);
        $receiptB = $this->submitToRealBillium($caller, $lineB, $metricDigest, null);
        $adapter->acknowledge($winB, $lineB, $receiptB);
        self::assertSame('1', $adapter->position($winB));
        self::assertSame(1, $this->billiumFactCount($caller, 'fact-z8-b1'));
        self::assertSame(1, $this->receiptCount(self::WINDOW_B));
        self::assertNull($this->workerDb()->table('entitlements.trf_outbox')->where('id', $b1['outbox_id'])->value('ack_receipt'));
    }

    public function test_z8_e51_rev2_waits_for_rev1_and_pre_commit_interruption_rolls_back(): void
    {
        $caller = $this->primaryCaller();
        $metricDigest = $this->registerMetric($caller);
        $adapter = $this->resolveRelay($this->bootDiApp($caller));
        $scope = $this->primaryScope($caller);

        $this->seedWindow(self::WINDOW_C, 'M_C', '2026-10');
        $rev1 = $this->seedBilliumOutboxLine(self::WINDOW_C, '1', 'fact-z8-rev', '1', '1000', null, $metricDigest);
        $this->seedBilliumOutboxLine(self::WINDOW_C, '2', 'fact-z8-rev', '2', '2000', $rev1['digest'], $metricDigest, $rev1['revision_id'], $rev1['revision_digest']);
        $this->setOutThrough(self::WINDOW_C, '2');

        $winC = $adapter->window(self::SPACE_UUID, self::WINDOW_C);
        $page = $adapter->poll($winC, '0');
        self::assertCount(2, $page);
        $lineRev1 = $page[0]['line'];
        $lineRev2 = $page[1]['line'];
        self::assertInstanceOf(BillableLine::class, $lineRev1);
        self::assertInstanceOf(BillableLine::class, $lineRev2);

        // E5.1/out-of-order: rev2 MUST wait for rev1 before Billium ingest AND at acknowledge().
        try {
            $adapter->ingest($winC, $lineRev2);
            self::fail('rev2 must be blocked before Billium ingest when rev1 is unacked.');
        } catch (LogicException $e) {
            self::assertStringContainsString('predecessor', $e->getMessage());
        }
        self::assertSame(0, $this->billiumFactCount($caller, 'fact-z8-rev'));

        try {
            $adapter->acknowledge($winC, $lineRev2, 'premature-rev2-rcpt');
            self::fail('rev2 acknowledge must fail when rev1 is unacked.');
        } catch (LogicException $e) {
            self::assertStringContainsString('predecessor_revision_unacknowledged', $e->getMessage());
        }
        self::assertSame(0, $this->receiptCount(self::WINDOW_C));
        self::assertSame('0', $adapter->position($winC));

        // Pre-commit interruption on rev1 acknowledge: throw on insert into trf_delivery_receipts inside tx -> rollback cleanly.
        $dispatcher = new Dispatcher();
        $this->directDb?->setEventDispatcher($dispatcher);
        $failOnce = true;
        $dispatcher->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$failOnce): void {
            if ($failOnce && str_contains($event->sql, 'insert into "trf_delivery_receipts"')) {
                $failOnce = false;
                throw new RuntimeException('simulated_pre_commit_crash');
            }
        });

        $rcpt1 = $this->submitToRealBillium($caller, $lineRev1, $metricDigest, null);
        try {
            $adapter->acknowledge($winC, $lineRev1, $rcpt1);
            self::fail('Simulated crash during acknowledge must fail.');
        } catch (RuntimeException $e) {
            self::assertSame('simulated_pre_commit_crash', $e->getMessage());
        } finally {
            $dispatcher->forget(QueryExecuted::class);
        }
        // Transaction rolled back -> zero receipts, position stays 0.
        self::assertSame(0, $this->receiptCount(self::WINDOW_C));
        self::assertSame('0', $adapter->position($winC));

        // Retry rev1 acknowledge commits cleanly -> position advances to 1.
        $adapter->acknowledge($winC, $lineRev1, $rcpt1);
        self::assertSame(1, $this->receiptCount(self::WINDOW_C));
        self::assertSame('1', $adapter->position($winC));

        // Now rev2 succeeds both in Billium and owner acknowledge -> position advances to 2.
        $prevBilliumDigest = $this->billiumFactDigest($caller, 'fact-z8-rev', 1);
        $rcpt2 = $this->submitToRealBillium($caller, $lineRev2, $metricDigest, $prevBilliumDigest);
        $adapter->acknowledge($winC, $lineRev2, $rcpt2);
        self::assertSame(2, $this->receiptCount(self::WINDOW_C));
        self::assertSame(2, $this->billiumFactCount($caller, 'fact-z8-rev'));
        self::assertSame('2', $adapter->position($winC));

        // Resolve allocations & attest empty input so SealWindow reaches delivery evidence and seals via DatabaseDeliveryEvidence.
        $this->resolveWindowAllocationsAndAttestEmptyInput(self::WINDOW_C);
        $sealed = (new SealWindow($this->streamStore(), new DatabaseDeliveryEvidence($this->streamStore(), $scope)))
            ->seal(self::SPACE_UUID, self::WINDOW_C);
        self::assertNotNull($sealed->manifest);
        self::assertSame('2', $sealed->manifest->outThrough);
        self::assertSame(1, $sealed->manifest->generation);
    }

    public function test_foreign_scope_and_guarded_legacy_ack_rollback(): void
    {
        $caller = $this->primaryCaller();
        $metricDigest = $this->registerMetric($caller);
        $adapter = $this->resolveRelay($this->bootDiApp($caller));

        $this->seedWindow(self::WINDOW_SEC, 'M_SEC', '2026-10');
        $line = $this->seedBilliumOutboxLine(self::WINDOW_SEC, '1', 'fact-z8-sec', '1', '100', null, $metricDigest);
        $this->setOutThrough(self::WINDOW_SEC, '1');
        $win = $adapter->window(self::SPACE_UUID, self::WINDOW_SEC);
        $lineObj = $adapter->poll($win, '0')[0]['line'];
        self::assertInstanceOf(BillableLine::class, $lineObj);

        $foreign = new Caller(self::SELLER, 'test', self::FOREIGN_INSTALLATION, 'worker', [self::SOURCE], ['saas-billing']);
        $foreignAdapter = $this->resolveRelay($this->bootDiApp($foreign));
        foreach ([
            'window' => static fn () => $foreignAdapter->window(self::SPACE_UUID, self::WINDOW_SEC),
            'position' => static fn () => $foreignAdapter->position($win),
            'poll' => static fn () => $foreignAdapter->poll($win, '0'),
            'ingest' => static fn () => $foreignAdapter->ingest($win, $lineObj),
            'acknowledge' => static fn () => $foreignAdapter->acknowledge($win, $lineObj, 'foreign-rcpt'),
        ] as $op => $call) {
            try {
                $call();
                self::fail("Foreign installation must be denied on {$op}.");
            } catch (LogicException $e) {
                if ($op === 'window') {
                    self::assertInstanceOf(FeedAccessDenied::class, $e->getPrevious());
                    self::assertSame('foreign_installation', $e->getPrevious()->getMessage());
                }
            }
        }
        self::assertSame(0, $this->billiumFactCount($caller, 'fact-z8-sec'));
        self::assertSame(0, $this->receiptCount(self::WINDOW_SEC));

        // Fail-closed when billable_feed_allowed_installations is empty (default config).
        try {
            $this->resolveRelay($this->bootDiApp($caller, allowedInstallations: []))->window(self::SPACE_UUID, self::WINDOW_SEC);
            self::fail('Empty billable_feed_allowed_installations must fail closed.');
        } catch (LogicException $e) {
            self::assertInstanceOf(FeedAccessDenied::class, $e->getPrevious());
            self::assertSame('foreign_installation', $e->getPrevious()->getMessage());
        }

        // Legacy ACK without explicit billable_feed_ack_v2_stopped=true fails closed.
        $unguardedLegacy = $this->resolveRelay($this->bootDiApp($caller, ackMode: 'legacy', v2Stopped: false));
        try {
            $unguardedLegacy->acknowledge($win, $lineObj, 'legacy-rcpt');
            self::fail('Legacy ACK must fail unless V2 writer is explicitly marked stopped.');
        } catch (LogicException $e) {
            self::assertStringContainsString('V2 writer is stopped', $e->getMessage());
        }

        // Legacy ACK even with v2Stopped=true still fails at PostgreSQL privilege check while UPDATE on trf_outbox is revoked (42501).
        $revokedLegacy = $this->resolveRelay($this->bootDiApp($caller, ackMode: 'legacy', v2Stopped: true));
        $this->assertSqlState('42501', static function () use ($revokedLegacy, $win, $lineObj): void {
            $revokedLegacy->acknowledge($win, $lineObj, 'legacy-rcpt');
        });

        // Invalid ACK mode fails closed at DI resolution.
        try {
            $this->resolveRelay($this->bootDiApp($caller, ackMode: 'invalid'));
            self::fail('Invalid ACK mode must throw.');
        } catch (InvalidArgumentException) {
            // expected
        }
        self::assertSame(0, $this->receiptCount(self::WINDOW_SEC));
        self::assertNull($this->workerDb()->table('entitlements.trf_outbox')->where('id', $line['outbox_id'])->value('ack_receipt'));
    }

    private function bootEnvironment(): void
    {
        $host = $this->requiredEnv('FLEXCRM_DB_CONTROL_HOST');
        $port = $this->requiredEnv('FLEXCRM_DB_CONTROL_PORT');
        $database = $this->requiredEnv('FLEXCRM_DB_CONTROL_DATABASE');
        $workerPass = $this->requiredEnv('FLEXCRM_DB_PASSWORD_CP_WORKER');
        $ownerPass = $this->requiredEnv('FLEXCRM_DB_CONTROL_PASSWORD');

        $connect = static function (string $user, string $pass, string $searchPath) use ($host, $port, $database): PDO {
            $pdo = new PDO("pgsql:host={$host};port={$port};dbname={$database};connect_timeout=5", $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                \Pdo\Pgsql::ATTR_DISABLE_PREPARES => true,
            ]);
            $pdo->exec("SET search_path = {$searchPath}");

            return $pdo;
        };

        $this->workerDb = new PostgresConnection($connect('cp_worker', $workerPass, self::SEARCH_PATH), $database, '', ['name' => 'control_plane', 'username' => 'cp_worker']);
        $this->directDb = new PostgresConnection($connect('cp_worker', $workerPass, self::SEARCH_PATH), $database, '', ['name' => 'control_plane::direct', 'username' => 'cp_worker']);
        $this->billingDb = new class($connect('cp_worker', $workerPass, 'billing, ext, pg_temp'), $database, '', ['name' => 'billing', 'username' => 'cp_worker']) extends PostgresConnection
        {
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                return parent::select(str_replace('public.billium_', 'billing.billium_', $query), $bindings, $useReadPdo, $fetchUsing);
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                return parent::selectOne(str_replace('public.billium_', 'billing.billium_', $query), $bindings, $useReadPdo);
            }

            public function statement($query, $bindings = []): bool
            {
                return parent::statement(str_replace('public.billium_', 'billing.billium_', $query), $bindings);
            }

            public function insert($query, $bindings = []): bool
            {
                return parent::insert(str_replace('public.billium_', 'billing.billium_', $query), $bindings);
            }

            public function update($query, $bindings = []): int
            {
                return parent::update(str_replace('public.billium_', 'billing.billium_', $query), $bindings);
            }
        };
        $ownerPdo = $connect('cp_migrator', $ownerPass, self::SEARCH_PATH);
        $ownerPdo->exec('SET ROLE cp_owner');
        $this->ownerDb = new PostgresConnection($ownerPdo, $database, '', ['name' => 'owner', 'username' => 'cp_migrator']);

        $app = new Application(dirname(__DIR__, 5));
        $app->instance('config', new ConfigRepository([
            'billium' => ['schema' => 'billing', 'connection' => 'billing'],
            'tariffler' => [
                'connection' => 'control_plane',
                'schema' => 'entitlements',
                'space_id' => self::SPACE_UUID,
                'billable_feed_reader' => 'v2',
                'billable_feed_ack' => 'v2',
                'seller_namespace' => 'flexcrm',
                'seller_type' => 'seller',
                'billium_source_namespace' => 'flexcrm',
                'billium_source_type' => 'source',
            ],
            'database' => [
                'default' => 'control_plane',
                'connections' => [
                    'central' => ['driver' => 'pgsql', 'database' => $database, 'username' => 'cp_worker', 'prefix' => ''],
                    'control_plane' => ['driver' => 'pgsql', 'database' => $database, 'username' => 'cp_worker', 'prefix' => ''],
                    'control_plane::direct' => ['driver' => 'pgsql', 'database' => $database, 'username' => 'cp_worker', 'prefix' => ''],
                    'billing' => ['driver' => 'pgsql', 'database' => $database, 'username' => 'cp_worker', 'prefix' => ''],
                ],
            ],
        ]));
        $app->instance('db', $this->dbManager());
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        Config::swap($app->make('config'));
        DB::swap($app->make('db'));
    }

    private function dbManager(): DatabaseManager
    {
        $worker = $this->workerDb();
        $direct = $this->directDb ?? throw new LogicException('Direct DB not booted.');
        $billing = $this->billingDb ?? throw new LogicException('Billing DB not booted.');
        $manager = $this->createStub(DatabaseManager::class);
        $manager->method('connection')->willReturnCallback(static fn (?string $name = null): PostgresConnection => match ($name) {
            'billing' => $billing,
            'control_plane::direct' => $direct,
            'central', 'control_plane', null => $worker,
            default => throw new InvalidArgumentException("Unexpected connection: {$name}"),
        });
        $manager->method('getConnections')->willReturn([
            'central' => $worker, 'control_plane' => $worker, 'control_plane::direct' => $direct, 'billing' => $billing,
        ]);

        return $manager;
    }

    private function revokeLegacyOutboxUpdate(): void
    {
        $this->ownerDb()->statement('REVOKE UPDATE (ack_digest, ack_receipt, ack_conflicted) ON entitlements.trf_outbox FROM cp_worker');
    }

    private function makeRunner(Caller $caller): DatabaseOperationRunner
    {
        $billing = $this->billingDb ?? throw new LogicException('Billing DB not booted.');
        $callers = $this->callerContext($caller);
        $admission = $this->createStub(RootAdmission::class);
        $admission->method('admitSession')->willReturnCallback(
            static fn (TransactionContext $tx): ?int => $tx->spec()->mode->financial() ? 1 : null,
        );
        $admission->method('appendCommit')->willReturn(1);
        $admission->method('admitModules')->willReturnCallback(
            static fn (TransactionContext $tx): array => array_fill_keys($tx->spec()->modules, 1),
        );

        return new DatabaseOperationRunner($billing, static fn (): CallerContext => $callers,
            new DatabaseIdempotencyStore($billing, 1000), $admission);
    }

    private function submitToRealBillium(Caller $caller, BillableLine $line, string $metricDigest, ?string $previousFactDigest): string
    {
        $manager = $this->dbManager();
        $options = new BilliumOptions(connection: 'billing');
        $callers = $this->callerContext($caller);
        $runner = $this->makeRunner($caller);
        $codec = Codec::forRevision(self::BILLIUM_TEST_SPEC);
        $values = json_decode($line->payload, true, flags: JSON_THROW_ON_ERROR);
        $mapping = $values['commercial_mapping'];
        $body = [
            'schema' => 'usage.fact.v2',
            'sellerRef' => $caller->sellerRef,
            'source' => self::SOURCE,
            'factId' => $line->factId,
            'revision' => (int) $line->exportRevision,
            'metricRef' => 'ai.credits',
            'metricVersion' => '1',
            'metricDigest' => $metricDigest,
            'unit' => 'token',
            'attribution' => [
                'customerRef' => $mapping['customerRef'],
                'billingAccountRef' => $mapping['billingAccountRef'],
                'subjectRef' => $mapping['subjectRef'],
                'componentRef' => $mapping['componentRef'],
                'agreementRef' => $mapping['agreementRef'],
                'agreementRevision' => (int) $mapping['agreementRevision'],
                'attributionVersion' => 'host_snapshot/1',
                'effectiveAt' => UsageFactV2Mapper::instant($mapping['periodStart']),
            ],
            'interval' => [
                'start' => UsageFactV2Mapper::instant($values['from']),
                'end' => UsageFactV2Mapper::instant($values['until']),
            ],
            'eventAt' => UsageFactV2Mapper::instant($values['from']),
            'receivedAt' => UsageFactV2Mapper::instant($values['until']),
            'value' => ['kind' => 'decimal', 'quantity' => $line->quantity],
            'grouping' => [],
            'billableStream' => [
                'mode' => 'normalized_net_billable',
                'policy' => 'exclusive_commercial_basis/1',
                'commercialBasisRef' => 'basis',
                'normalizationRef' => 'mapping',
            ],
            'provenance' => [
                'collector' => 'tariffler-billable-feed',
                'version' => '1',
                'sourceRef' => $line->spaceId.':'.$line->outboxId,
                'sourceDigest' => 'sha256:'.$line->digest,
            ],
        ];
        if ($previousFactDigest !== null) {
            $body['correction'] = [
                'correctionRef' => 'tariffler:'.$line->outboxId,
                'supersedesRevision' => (int) $line->exportRevision - 1,
                'originalFactDigest' => $previousFactDigest,
            ];
        }
        $body['digest'] = $codec->digest($body);
        $fact = $codec->decode($codec->canonicalize($body));
        self::assertInstanceOf(UsageFactV2::class, $fact);
        $snapshot = new AttributionSnapshot(
            $caller->sellerRef,
            $fact->attribution,
            $line->mappingRef,
            UsageFactV2Mapper::instant($mapping['periodStart']),
            UsageFactV2Mapper::instant($mapping['periodEnd']),
            $mapping['periodRef'],
            UsageFactV2Mapper::instant($mapping['periodStart']),
            UsageFactV2Mapper::instant($mapping['periodEnd']),
        );
        $attribution = new class($caller, $fact->digest, $snapshot) implements UsageAttribution
        {
            public function __construct(private readonly Caller $caller, private readonly string $digest, private readonly AttributionSnapshot $snapshot) {}

            public function resolve(Caller $caller, UsageFactV2 $fact): ?AttributionSnapshot
            {
                return $caller == $this->caller && hash_equals($this->digest, $fact->digest) ? $this->snapshot : null;
            }
        };
        $usage = new DatabaseUsage($manager, $runner, $callers, $attribution, $codec, $options);
        $receipt = $usage->submitUsageFact($fact);
        self::assertContains($receipt->result, ['accepted', 'duplicate']);
        self::assertTrue(hash_equals($fact->digest, $receipt->factDigest));

        return $receipt->receiptRef;
    }

    private function registerMetric(Caller $caller): string
    {
        $manager = $this->dbManager();
        $options = new BilliumOptions(connection: 'billing');
        $callers = $this->callerContext($caller);
        $runner = $this->makeRunner($caller);
        $codec = Codec::forRevision(self::BILLIUM_TEST_SPEC);
        $body = [
            'schema' => 'usage.metric.v1', 'sellerRef' => $caller->sellerRef, 'metricRef' => 'ai.credits',
            'metricVersion' => '1', 'unit' => 'token', 'quantityPrecision' => 'decimal_24_9/1',
            'sourceSelection' => ['sources' => [self::SOURCE], 'filters' => []],
            'model' => ['id' => 'additive_sum', 'version' => 1], 'extraction' => ['kind' => 'decimal_field', 'field' => 'quantity'],
            'groupingDimensions' => [], 'attributionPolicy' => ['id' => 'immutable_host_snapshot', 'version' => 1],
            'effectiveCutoffPolicy' => ['id' => 'event_at', 'version' => 1],
            'correctionPolicy' => ['id' => 'replace_same_fact_revision', 'version' => 1],
            'latePolicy' => ['id' => 'original_period_adjustment', 'version' => 1],
            'finalityPolicy' => ['id' => 'source_watermark', 'version' => 1],
            'billableStream' => ['mode' => 'normalized_net_billable', 'policy' => 'exclusive_commercial_basis/1',
                'commercialBasisRef' => 'basis', 'normalizationRef' => 'mapping'],
        ];
        $body['digest'] = $codec->digest($body);
        $metric = $codec->decode($codec->canonicalize($body));
        self::assertInstanceOf(MetricVersion::class, $metric);
        $usage = new DatabaseUsage($manager, $runner, $callers, new UnresolvedAttribution(), $codec, $options);
        $usage->registerMetric($metric);

        return $metric->digest;
    }

    /** @param list<string>|null $allowedInstallations */
    private function bootDiApp(
        Caller $caller,
        string $ackMode = 'v2',
        bool $v2Stopped = false,
        ?array $allowedInstallations = null,
    ): Application {
        $database = $this->requiredEnv('FLEXCRM_DB_CONTROL_DATABASE');
        $app = new Application(dirname(__DIR__, 5).'/apps/central');
        $config = new ConfigRepository([
            'packman' => ['schema' => ['auto_load_migrations' => false]],
            'billium' => ['environment' => 'test', 'schema' => 'billing', 'connection' => 'billing'],
            'saas_billing' => ['process_ref' => 'q13-relay'],
            'tariffler' => [
                'connection' => 'control_plane',
                'schema' => 'entitlements',
                'auto_load_migrations' => false,
                'space_id' => self::SPACE_UUID,
                'billable_feed_reader' => 'v2',
                'billable_feed_ack' => $ackMode,
                'billable_feed_ack_v2_stopped' => $v2Stopped,
                'billable_feed_allowed_installations' => $allowedInstallations ?? [self::INSTALLATION],
                'seller_namespace' => 'flexcrm',
                'seller_type' => 'seller',
                'billium_source_namespace' => 'flexcrm',
                'billium_source_type' => 'source',
            ],
            'database' => [
                'default' => 'control_plane',
                'connections' => [
                    'central' => ['driver' => 'pgsql', 'database' => $database, 'username' => 'cp_worker', 'prefix' => ''],
                    'control_plane' => ['driver' => 'pgsql', 'database' => $database, 'username' => 'cp_worker', 'prefix' => ''],
                    'control_plane::direct' => ['driver' => 'pgsql', 'database' => $database, 'username' => 'cp_worker', 'prefix' => ''],
                    'billing' => ['driver' => 'pgsql', 'database' => $database, 'username' => 'cp_worker', 'prefix' => ''],
                ],
            ],
        ]);
        $dbManager = $this->dbManager();
        $app->instance('config', $config);
        $app->instance(ConfigContract::class, $config);
        $app->instance('db', $dbManager);
        $app->instance(DatabaseManager::class, $dbManager);

        $closures = $this->createStub(BillableWindowClosure::class);
        $closures->method('close')->willReturn(null);

        $app->register(EntitlementsServiceProvider::class);
        $app->register(SaasBillingServiceProvider::class);
        $app->instance(ClockInterface::class, new MockClock('2026-11-01T01:00:00Z'));
        $app->instance(CallerContext::class, $this->callerContext($caller));
        $app->instance(BillableWindowClosure::class, $closures);
        $app->instance(
            BilliumUsageFactV2Ingester::class,
            (new ReflectionClass(BilliumUsageFactV2Ingester::class))->newInstanceWithoutConstructor(),
        );

        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        Config::swap($config);
        DB::swap($dbManager);

        return $app;
    }

    private function resolveRelay(Application $app): BillableFeedRelayAdapter
    {
        $relay = $app->make(UsageRelay::class);
        self::assertInstanceOf(BillableFeedRelayAdapter::class, $relay);

        return $relay;
    }

    private function streamStore(): StreamStore
    {
        return new StreamStore(new UsageStore(new QuotaStore(), new AuthorityHeads(), new CommandJournal()));
    }

    private function callerContext(Caller $caller): CallerContext
    {
        $ctx = $this->createStub(CallerContext::class);
        $ctx->method('current')->willReturn($caller);

        return $ctx;
    }

    private function primaryCaller(): Caller
    {
        return new Caller(self::SELLER, 'test', self::INSTALLATION, 'worker', [self::SOURCE], ['saas-billing']);
    }

    private function primaryScope(Caller $caller): FeedScope
    {
        return new FeedScope(
            self::SPACE_UUID,
            $caller->installationRef,
            new Ref('flexcrm', 'seller', self::SELLER),
            $caller->environment,
            new Ref('flexcrm', 'source', self::SOURCE),
        );
    }

    private function seedSpace(): void
    {
        $this->ownerDb()->table('entitlements.trf_spaces')->insertOrIgnore([
            'id' => self::SPACE_UUID,
            'seller_namespace' => 'flexcrm',
            'seller_type' => 'seller',
            'seller_external_id' => self::SELLER,
            'environment' => 'test',
            'namespace' => 'flexcrm',
            'space_key' => 'q13-space',
        ]);
    }

    private function seedWindow(string $id, string $partition, string $period): void
    {
        $this->ownerDb()->table('entitlements.trf_stream_windows')->insert([
            'space_id' => self::SPACE_UUID,
            'id' => $id,
            'export_partition' => $partition,
            'period_ref' => $period,
            'starts_at' => CatalogStore::timestamp($this->startsAt),
            'ends_at' => CatalogStore::timestamp($this->endsAt),
            'basis_refs' => '[]',
            'required_inputs' => '{}',
            'seller_ref' => (new Ref('flexcrm', 'seller', self::SELLER))->key(),
            'environment' => 'test',
            'billium_source_ref' => (new Ref('flexcrm', 'source', self::SOURCE))->key(),
            'status' => 'open',
            'generation' => 1,
        ]);
    }

    /** @return array{outbox_id: string, out_seq: string, digest: string, revision_id: string, revision_digest: string} */
    private function seedBilliumOutboxLine(
        string $windowId,
        string $seq,
        string $factId,
        string $exportRevision,
        string $quantity,
        ?string $predecessorDigest,
        string $metricDigest,
        ?string $predecessorRevisionId = null,
        ?string $predecessorRevisionDigest = null,
    ): array {
        $db = $this->ownerDb();
        $snapshotId = (string) Str::uuid();
        $revisionId = (string) Str::uuid();
        $revisionDigest = hash('sha256', 'rev:'.$factId.':'.$exportRevision);
        $outboxId = (string) Str::uuid();
        $meterId = (string) Str::uuid();
        $worker = new Ref('flexcrm', 'source', 'worker');

        $db->table('entitlements.trf_meters')->insert([
            'space_id' => self::SPACE_UUID,
            'id' => $meterId,
            'meter_key' => 'ai_credits_'.$factId.'_r'.$exportRevision,
            'version' => 'v1',
            'unit' => 'credit',
            'scale' => 0,
            'aggregation' => 'additive',
            'dimension_schema' => '{}',
            'handler_id' => 'additive',
            'handler_version' => '1.0',
            'digest' => hash('sha256', 'meter:'.$factId.':'.$exportRevision),
        ]);
        $db->table('entitlements.trf_decision_snapshots')->insert([
            'space_id' => self::SPACE_UUID,
            'id' => $snapshotId,
            'format_version' => 1,
            'effective_at' => CatalogStore::timestamp($this->startsAt),
            'known_seq' => (int) $exportRevision,
            'original_basis_ref' => (new Ref('flexcrm', 'basis', 'M1'))->key(),
            'period_ref' => '2026-10',
            'body' => CanonicalJson::encode((object) ['windows' => [['id' => $windowId]]]),
            'digest' => hash('sha256', 'snap:'.$factId.':'.$exportRevision),
        ]);
        $db->transaction(function () use ($db, $revisionId, $revisionDigest, $worker, $factId, $exportRevision, $snapshotId, $meterId, $quantity, $predecessorRevisionId, $predecessorRevisionDigest): void {
            $row = [
                'space_id' => self::SPACE_UUID,
                'id' => $revisionId,
                'source_ref' => $worker->key(),
                'fact_id' => $factId,
                'revision' => (int) $exportRevision,
                'snapshot_id' => $snapshotId,
                'meter_id' => $meterId,
                'unit' => 'credit',
                'quantity' => $quantity,
                'physical_breakdown' => '{}',
                'started_at' => CatalogStore::timestamp($this->startsAt),
                'ended_at' => CatalogStore::timestamp($this->startsAt->modify('+1 minute')),
                'evidence_ref' => (new Ref('flexcrm', 'evidence', $factId.'-r'.$exportRevision))->key(),
                'digest' => $revisionDigest,
                'result_body' => '{}',
            ];
            if ((int) $exportRevision > 1) {
                $row['predecessor_id'] = $predecessorRevisionId;
                $row['predecessor_digest'] = $predecessorRevisionDigest;
                $row['reason_ref'] = (new Ref('flexcrm', 'reason', 'correction'))->key();
            }
            $db->table('entitlements.trf_usage_revisions')->insert($row);
            $db->table('entitlements.trf_usage_allocations')->insert([
                'space_id' => self::SPACE_UUID,
                'id' => (string) Str::uuid(),
                'usage_revision_id' => $revisionId,
                'slice_key' => 'seed',
                'kind' => 'unresolved',
                'quantity' => $quantity,
                'reason' => 'seed_for_q13_test',
            ]);
        });

        $values = [
            'schema' => 'tariffler.billable-line.v1',
            'space' => self::SPACE_UUID,
            'window_id' => $windowId,
            'out_seq' => $seq,
            'line_key' => $factId,
            'fact_id' => $factId,
            'export_revision' => $exportRevision,
            'unit' => 'credit',
            'meter' => 'ai.credits',
            'quantity' => $quantity,
            'mapping_ref' => 'mapping',
            'predecessor_digest' => $predecessorDigest,
            'commercial_basis' => 'basis',
            'from' => '2026-10-01T00:00:00Z',
            'until' => '2026-11-01T00:00:00Z',
            'commercial_mapping' => [
                'metricVersion' => '1', 'metricDigest' => $metricDigest, 'customerRef' => 'customer', 'billingAccountRef' => 'payer',
                'subjectRef' => 'subject', 'componentRef' => 'component', 'agreementRef' => 'agreement', 'agreementRevision' => 1,
                'periodRef' => 'october', 'periodStart' => '2026-10-01T00:00:00Z', 'periodEnd' => '2026-11-01T00:00:00Z',
                'normalizationRef' => 'mapping', 'creditsPerUnit' => '0.0001',
            ],
        ];
        $payload = (new JcsCanonicalizer())->canonicalize(json_encode($values, JSON_THROW_ON_ERROR), zeroFloat: true);
        $digest = hash('sha256', $payload);
        $db->table('entitlements.trf_outbox')->insert([
            'space_id' => self::SPACE_UUID,
            'id' => $outboxId,
            'window_id' => $windowId,
            'out_seq' => $seq,
            'line_key' => $factId,
            'source_ref' => $worker->key(),
            'fact_id' => $factId,
            'export_revision' => $exportRevision,
            'usage_revision_id' => $revisionId,
            'mapping_ref' => 'mapping',
            'quantity' => $quantity,
            'payload' => $payload,
            'digest' => $digest,
        ]);

        return [
            'outbox_id' => $outboxId,
            'out_seq' => $seq,
            'digest' => $digest,
            'revision_id' => $revisionId,
            'revision_digest' => $revisionDigest,
        ];
    }

    private function setOutThrough(string $windowId, string $through): void
    {
        $db = $this->ownerDb();
        $exists = $db->table('entitlements.trf_outbox_sequences')
            ->where(['space_id' => self::SPACE_UUID, 'window_id' => $windowId])->exists();
        if ($exists) {
            $db->table('entitlements.trf_outbox_sequences')
                ->where(['space_id' => self::SPACE_UUID, 'window_id' => $windowId])
                ->update(['out_through' => $through]);
        } else {
            $db->table('entitlements.trf_outbox_sequences')->insert([
                'space_id' => self::SPACE_UUID,
                'window_id' => $windowId,
                'out_through' => $through,
            ]);
        }
    }

    private function resolveWindowAllocationsAndAttestEmptyInput(string $windowId): void
    {
        $db = $this->ownerDb();
        $allocs = $db->table('entitlements.trf_usage_allocations as a')
            ->join('entitlements.trf_usage_revisions as r', function ($join): void {
                $join->on('r.space_id', '=', 'a.space_id')->on('r.id', '=', 'a.usage_revision_id');
            })
            ->join('entitlements.trf_decision_snapshots as s', function ($join): void {
                $join->on('s.space_id', '=', 'r.space_id')->on('s.id', '=', 'r.snapshot_id');
            })
            ->where('a.space_id', self::SPACE_UUID)
            ->whereJsonContains('s.body->windows', [['id' => $windowId]])
            ->select('a.id', 'a.usage_revision_id', 'a.quantity')
            ->get();
        foreach ($allocs as $alloc) {
            $db->table('entitlements.trf_resolutions')->insert([
                'space_id' => self::SPACE_UUID,
                'id' => (string) Str::uuid(),
                'allocation_id' => $alloc->id,
                'usage_revision_id' => $alloc->usage_revision_id,
                'resolution_ref' => 'res-'.$alloc->id,
                'source_ref' => (new Ref('flexcrm', 'source', 'worker'))->key(),
                'quantity' => $alloc->quantity,
                'disposition' => 'platform_absorbed',
                'reason_ref' => (new Ref('flexcrm', 'reason', 'q13_seed'))->key(),
                'evidence_ref' => (new Ref('flexcrm', 'evidence', 'q13_seed'))->key(),
                'evidence_digest' => hash('sha256', 'q13:res:'.$alloc->id),
                'reviewer_ref' => (new Ref('flexcrm', 'actor', 'q13'))->key(),
            ]);
        }
        $source = (new Ref('flexcrm', 'source', 'worker'))->key();
        $partition = 'input-'.$windowId;
        $db->table('entitlements.trf_window_sources')->insert([
            'space_id' => self::SPACE_UUID,
            'window_id' => $windowId,
            'input_partition' => $partition,
            'source_ref' => $source,
        ]);
        $db->table('entitlements.trf_source_attestations')->insert([
            'space_id' => self::SPACE_UUID,
            'window_id' => $windowId,
            'input_partition' => $partition,
            'source_ref' => $source,
            'generation' => 1,
            'first_seq' => null,
            'last_seq' => null,
            'count' => '0',
            'digest' => DeliveryDigest::pairs([]),
            'watermark' => CatalogStore::timestamp($this->endsAt),
        ]);
        $db->table('entitlements.trf_stream_windows')
            ->where(['space_id' => self::SPACE_UUID, 'id' => $windowId])
            ->update(['required_inputs' => json_encode([$partition => json_decode($source, true, flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR)]);
    }

    private function billiumFactCount(Caller $caller, string $factId): int
    {
        $billing = $this->billingDb ?? throw new LogicException('Billing DB not booted.');

        return $billing->transaction(static function () use ($billing, $caller, $factId): int {
            RlsSessionContext::apply($billing, $caller);

            return $billing->table('billing.billium_usage_fact')->useWritePdo()->where('fact_id', $factId)->count();
        });
    }

    private function billiumFactDigest(Caller $caller, string $factId, int $revision): string
    {
        $billing = $this->billingDb ?? throw new LogicException('Billing DB not booted.');

        return $billing->transaction(static function () use ($billing, $caller, $factId, $revision): string {
            RlsSessionContext::apply($billing, $caller);
            $digest = $billing->table('billing.billium_usage_fact')->useWritePdo()
                ->where(['fact_id' => $factId, 'revision' => $revision])->value('digest');
            self::assertIsString($digest);

            return $digest;
        });
    }

    private function receiptCount(string $windowId): int
    {
        return $this->workerDb()->table('entitlements.trf_delivery_receipts')
            ->where(['space_id' => self::SPACE_UUID, 'window_id' => $windowId])->count();
    }

    private function assertSqlState(string $expected, callable $action): void
    {
        try {
            $action();
            self::fail("Expected SQLSTATE {$expected}.");
        } catch (Throwable $e) {
            if (!CommandJournal::hasSqlState($e, $expected)) {
                throw $e;
            }
            self::assertTrue(CommandJournal::hasSqlState($e, $expected));
        }
    }

    private function workerDb(): PostgresConnection
    {
        return $this->workerDb ?? throw new LogicException('Worker DB not booted.');
    }

    private function ownerDb(): PostgresConnection
    {
        return $this->ownerDb ?? throw new LogicException('Owner DB not booted.');
    }

    private function requiredEnv(string $name): string
    {
        $value = getenv($name);
        self::assertIsString($value, "Required env {$name}");

        return $value;
    }
}
