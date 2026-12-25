<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Feature;

use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use DateTimeImmutable;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Contracts\UsageRelay;
use FlexCrm\Modules\Billing\Infrastructure\SaasBillingServiceProvider;
use FlexCrm\Modules\Billing\Infrastructure\Usage\BillableFeedRelayAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Usage\BilliumUsageFactV2Ingester;
use FlexCrm\Modules\Billing\Infrastructure\Usage\Ed25519WindowClosureVerifier;
use FlexCrm\Modules\Entitlements\Contracts\BillableWindowClosure;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsServiceProvider;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmDeliveryEvidence;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmFeedScopeAuthorizer;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigContract;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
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
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Delivery\DatabaseBillableFeed;
use Tariffler\Quotas\Delivery\DeliveryDigest;
use Tariffler\Quotas\Delivery\SealWindow;
use Tariffler\Quotas\Enums\FeedPositionStatus;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageStore;
use Throwable;

/**
 * Q11 live PostgreSQL 19 integration tests for BillableFeedRelayAdapter:
 * - Z7 missing receipt (1 & 3 acked, 2 missing) + concurrent row 4 + parity between v2 and legacy on boundary 3
 * - Z7 physical gap at seq 2 (1 & 3 physically present with acks, 2 missing) blocking close
 * - Foreign installation / seller / environment / source / missing owner namespace fail closed
 * - Rollback to legacy reader on same boundary with zero extra ACKs
 * - Full-page boundary (100 / 101 lines) and empty window
 */
#[Group('postgres')]
final class BillableFeedRelayQ11PostgresTest extends TestCase
{
    private const string SPACE_UUID = '01940000-0000-7000-8000-000000000111';

    private const string WINDOW_Z7 = '01940000-0000-7000-8000-000000000112';

    private const string WINDOW_GAP = '01940000-0000-7000-8000-000000000113';

    private const string WINDOW_EMPTY = '01940000-0000-7000-8000-000000000114';

    private const string WINDOW_PAGE = '01940000-0000-7000-8000-000000000115';

    private const string WINDOW_SEC = '01940000-0000-7000-8000-000000000116';

    private const string SELLER = 'seller-q11';

    private const string INSTALLATION = 'install-q11-primary';

    private const string FOREIGN_INSTALLATION = 'install-q11-foreign';

    private const string SOURCE = 'tariffler';

    private const string SEARCH_PATH = 'provisioning, identity, entitlements, billing, ai_metering, integration, ext, pg_temp';

    private ?PostgresConnection $workerDb = null;

    private ?PostgresConnection $ownerDb = null;

    private ?PostgresConnection $directDb = null;

    private ?Application $app = null;

    private ?Container $previousContainer = null;

    private DateTimeImmutable $startsAt;

    private DateTimeImmutable $endsAt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startsAt = new DateTimeImmutable('2026-11-01T00:00:00.000000Z');
        $this->endsAt = new DateTimeImmutable('2026-12-01T00:00:00.000000Z');
        $this->previousContainer = Container::getInstance();
        $this->bootEnvironment();
        $this->seedSpace();
    }

    protected function tearDown(): void
    {
        foreach ([$this->workerDb, $this->ownerDb, $this->directDb] as $conn) {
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
        $this->ownerDb = null;
        $this->directDb = null;
        if ($this->previousContainer !== null) {
            Container::setInstance($this->previousContainer);
        }
        Facade::clearResolvedInstances();
        parent::tearDown();
    }

    public function test_z7_missing_receipt_concurrent_row_4_parity_no_extra_ack_and_rollback(): void
    {
        $this->seedWindow(self::WINDOW_Z7, 'M1', '2026-11', $this->sellerRef(), 'test', $this->sourceRef());
        $l1 = $this->seedOutboxLine(self::WINDOW_Z7, '1', '100', 'z7-fact-1');
        $l2 = $this->seedOutboxLine(self::WINDOW_Z7, '2', '200', 'z7-fact-2');
        $l3 = $this->seedOutboxLine(self::WINDOW_Z7, '3', '300', 'z7-fact-3');
        $this->setOutThrough(self::WINDOW_Z7, '3');

        $caller = $this->primaryCaller();
        // Legacy-ACK parity profile (ack='legacy') resolves FlexCrmDeliveryEvidence via real DI.
        $v2App = $this->bootDiApp($caller, readerMode: 'v2', ackMode: 'legacy');
        $v2Adapter = $this->resolveRelay($v2App);
        $feed = $v2App->make(BillableFeedV2::class);
        self::assertInstanceOf(DatabaseBillableFeed::class, $feed);
        self::assertSame($feed, $v2App->make(BillableFeed::class));
        self::assertInstanceOf(FlexCrmFeedScopeAuthorizer::class, $v2App->make(FeedScopeAuthorizer::class));
        self::assertInstanceOf(FlexCrmDeliveryEvidence::class, (new ReflectionProperty($feed, 'evidence'))->getValue($feed));
        $legacyAdapter = $this->resolveRelay($this->bootDiApp($caller, readerMode: 'legacy', ackMode: 'legacy'));

        // Compare window() and poll() on boundary 3 between v2 and legacy.
        $wV2 = $v2Adapter->window(self::SPACE_UUID, self::WINDOW_Z7);
        $wLegacy = $legacyAdapter->window(self::SPACE_UUID, self::WINDOW_Z7);
        self::assertSame('3', $wV2->outThrough);
        self::assertSame($this->windowSnapshot($wLegacy), $this->windowSnapshot($wV2));

        // Direct DI-resolved BillableFeedV2 page 1 (limit=2) reads 1,2.
        $scope = $this->primaryScope($caller);
        $boundary3 = $feed->openWindow($scope, self::WINDOW_Z7);
        $page1 = $feed->readPage($scope, $boundary3, '0', 2);
        self::assertSame(['1', '2'], array_map(static fn (BillableLine $l): string => $l->outSeq, $page1->lines));
        self::assertTrue($page1->hasMore);

        // Concurrently insert row 4 and advance out_through to 4 mid-pass.
        $l4 = $this->seedOutboxLine(self::WINDOW_Z7, '4', '400', 'z7-fact-4');
        $this->setOutThrough(self::WINDOW_Z7, '4');

        // Page 2 and adapter poll on boundary 3 MUST stop at 3 (no row 4).
        $page2 = $feed->readPage($scope, $boundary3, $page1->nextCursor, 2);
        self::assertSame(['3'], array_map(static fn (BillableLine $l): string => $l->outSeq, $page2->lines));
        self::assertFalse($page2->hasMore);

        $pollV2 = $v2Adapter->poll($wV2, '0');
        $pollLegacy = $legacyAdapter->poll($wLegacy, '0');
        self::assertSame(['1', '2', '3'], array_column($pollV2, 'sequence'));
        self::assertSame(array_column($pollLegacy, 'sequence'), array_column($pollV2, 'sequence'));
        foreach ($pollV2 as $idx => $entry) {
            self::assertEquals($pollLegacy[$idx]['line'], $entry['line']);
            self::assertSame($pollLegacy[$idx]['line']->payload, $entry['line']->payload);
            self::assertSame($pollLegacy[$idx]['line']->digest, $entry['line']->digest);
            self::assertSame($pollLegacy[$idx]['line']->quantity, $entry['line']->quantity);
        }

        // Z7 missing receipt: save receipts 1 and 3 only (leave 2 unacked).
        $this->seedAck($l1['outbox_id'], $l1['digest'], 'billium-rcpt-1');
        $this->seedAck($l3['outbox_id'], $l3['digest'], 'billium-rcpt-3');
        $acksBeforeReads = $this->ackSnapshot(self::WINDOW_Z7);

        // Both v2 and legacy report contiguous position = 1; reads never mutate ACKs.
        self::assertSame('1', $v2Adapter->position($wV2));
        self::assertSame('1', $legacyAdapter->position($wLegacy));
        $posV2 = $feed->position($scope, $boundary3);
        self::assertSame('1', $posV2->confirmedThrough);
        self::assertSame(FeedPositionStatus::MissingReceipt, $posV2->status);
        self::assertSame('2', $posV2->firstGapSeq);
        self::assertTrue($posV2->blocksSeal);
        self::assertSame($acksBeforeReads, $this->ackSnapshot(self::WINDOW_Z7), 'Reads must never write a second ACK.');
        self::assertNull($v2Adapter->closure($wV2));

        // Acknowledge 2 -> both v2 and legacy reach contiguous position 3 on boundary 3.
        $this->seedAck($l2['outbox_id'], $l2['digest'], 'billium-rcpt-2');
        self::assertSame('3', $v2Adapter->position($wV2));
        self::assertSame('3', $legacyAdapter->position($wLegacy));
        self::assertSame(FeedPositionStatus::Continuous, $feed->position($scope, $boundary3)->status);

        // Next pass captures boundary 4 and reads row 4 after 3.
        $w4 = $v2Adapter->window(self::SPACE_UUID, self::WINDOW_Z7);
        self::assertSame('4', $w4->outThrough);
        $nextPass = $v2Adapter->poll($w4, '3');
        self::assertCount(1, $nextPass);
        self::assertSame('4', $nextPass[0]['sequence']);
        self::assertSame($l4['outbox_id'], $nextPass[0]['line']->outboxId);

        // Rollback check: switching reader back to legacy on the same boundary 4 preserves position 3.
        self::assertSame('3', $legacyAdapter->position($w4));
        $legacyNext = $legacyAdapter->poll($w4, '3');
        self::assertSame(['4'], array_column($legacyNext, 'sequence'));
        self::assertEquals($nextPass[0]['line'], $legacyNext[0]['line']);
    }

    public function test_z7_physical_gap_at_seq_2_blocks_close_even_with_acks_1_and_3(): void
    {
        $this->seedWindow(self::WINDOW_GAP, 'M_GAP', '2026-11', $this->sellerRef(), 'test', $this->sourceRef());
        $l1 = $this->seedOutboxLine(self::WINDOW_GAP, '1', '100', 'gap-fact-1');
        // Physically omit row 2 while out_through = 3.
        $l3 = $this->seedOutboxLine(self::WINDOW_GAP, '3', '300', 'gap-fact-3');
        $this->setOutThrough(self::WINDOW_GAP, '3');
        $this->seedAck($l1['outbox_id'], $l1['digest'], 'billium-gap-1');
        $this->seedAck($l3['outbox_id'], $l3['digest'], 'billium-gap-3');

        $caller = $this->primaryCaller();
        $v2App = $this->bootDiApp($caller, readerMode: 'v2', ackMode: 'legacy');
        $v2Adapter = $this->resolveRelay($v2App);
        $feed = $v2App->make(BillableFeedV2::class);
        $legacyAdapter = $this->resolveRelay($this->bootDiApp($caller, readerMode: 'legacy', ackMode: 'legacy'));
        $scope = $this->primaryScope($caller);

        $wV2 = $v2Adapter->window(self::SPACE_UUID, self::WINDOW_GAP);
        $boundary = $feed->openWindow($scope, self::WINDOW_GAP);

        // v2 MUST NOT treat 3 as continuous when 2 is physically missing.
        self::assertSame('1', $v2Adapter->position($wV2));
        $pos = $feed->position($scope, $boundary);
        self::assertSame('1', $pos->confirmedThrough);
        self::assertSame(FeedPositionStatus::PhysicalGap, $pos->status);
        self::assertSame('2', $pos->firstGapSeq);
        self::assertTrue($pos->blocksSeal);
        self::assertSame('outbox_gap', $pos->reason);

        // Page from 0 returns only seq 1; poll from 1 throws explicit gap error.
        $pollFrom0 = $v2Adapter->poll($wV2, '0');
        self::assertSame(['1'], array_column($pollFrom0, 'sequence'));
        try {
            $v2Adapter->poll($wV2, '1');
            self::fail('poll() from 1 must reject physical gap at 2.');
        } catch (LogicException $e) {
            self::assertStringContainsString('sequence gap', $e->getMessage());
        }

        // Closure is blocked (returns null), and SealWindow refuses to seal specifically with outbox_gap_or_digest.
        self::assertNull($v2Adapter->closure($wV2));
        $this->resolveWindowAllocationsAndAttestEmptyInput(self::WINDOW_GAP);
        $sealResult = (new SealWindow($this->streamStore(), $this->deliveryEvidence()))->seal(self::SPACE_UUID, self::WINDOW_GAP);
        self::assertNull($sealResult->manifest);
        self::assertSame('outbox_gap_or_digest', $sealResult->reason);

        // Contrast with legacy position() which only scans present rows and falsely reports 3.
        self::assertSame('3', $legacyAdapter->position($wV2));
    }

    public function test_foreign_installation_seller_environment_source_and_conflict_fail_closed(): void
    {
        $this->seedWindow(self::WINDOW_SEC, 'M_SEC', '2026-11', $this->sellerRef(), 'test', $this->sourceRef());
        $this->seedOutboxLine(self::WINDOW_SEC, '1', '100', 'sec-fact-1');
        $l2 = $this->seedOutboxLine(self::WINDOW_SEC, '2', '200', 'sec-fact-2');
        $this->setOutThrough(self::WINDOW_SEC, '2');

        $primaryCaller = $this->primaryCaller();
        $primaryApp = $this->bootDiApp($primaryCaller, readerMode: 'v2', ackMode: 'v2');
        $primaryFeed = $primaryApp->make(BillableFeedV2::class);
        self::assertInstanceOf(DatabaseBillableFeed::class, $primaryFeed);
        self::assertSame($primaryFeed, $primaryApp->make(BillableFeed::class));
        self::assertInstanceOf(FlexCrmFeedScopeAuthorizer::class, $primaryApp->make(FeedScopeAuthorizer::class));
        self::assertInstanceOf(FlexCrmDeliveryEvidence::class, $primaryApp->make(DeliveryEvidence::class));
        self::assertNull((new ReflectionProperty($primaryFeed, 'evidence'))->getValue($primaryFeed));

        $primaryAdapter = $this->resolveRelay($primaryApp);
        $window = $primaryAdapter->window(self::SPACE_UUID, self::WINDOW_SEC);
        $line = $primaryAdapter->poll($window, '0')[0]['line'];
        self::assertInstanceOf(BillableLine::class, $line);
        $acksBefore = $this->ackSnapshot(self::WINDOW_SEC);
        $receiptsBefore = $this->workerDb()->table('entitlements.trf_delivery_receipts')
            ->where(['space_id' => self::SPACE_UUID, 'window_id' => self::WINDOW_SEC])->count();

        $foreignCallers = [
            'foreign_installation' => new Caller(self::SELLER, 'test', self::FOREIGN_INSTALLATION, 'worker', [self::SOURCE], ['saas-billing']),
            'foreign_seller' => new Caller('seller-other', 'test', self::INSTALLATION, 'worker', [self::SOURCE], ['saas-billing']),
            'foreign_env' => new Caller(self::SELLER, 'live', self::INSTALLATION, 'worker', [self::SOURCE], ['saas-billing']),
            'foreign_source' => new Caller(self::SELLER, 'test', self::INSTALLATION, 'worker', ['other-source'], ['saas-billing']),
            'missing_owner' => new Caller(self::SELLER, 'test', self::INSTALLATION, 'worker', [self::SOURCE], ['other-owner']),
        ];

        foreach ($foreignCallers as $label => $foreign) {
            $foreignAdapter = $this->resolveRelay($this->bootDiApp($foreign, readerMode: 'v2', ackMode: 'v2'));
            foreach ([
                'window' => static fn () => $foreignAdapter->window(self::SPACE_UUID, self::WINDOW_SEC),
                'position' => static fn () => $foreignAdapter->position($window),
                'poll' => static fn () => $foreignAdapter->poll($window, '0'),
                'ingest' => static fn () => $foreignAdapter->ingest($window, $line),
                'acknowledge' => static fn () => $foreignAdapter->acknowledge($window, $line, 'foreign-rcpt'),
            ] as $op => $call) {
                try {
                    $call();
                    self::fail("Expected LogicException for {$label}::{$op}.");
                } catch (LogicException $e) {
                    if ($label === 'foreign_installation' && $op === 'window') {
                        self::assertInstanceOf(FeedAccessDenied::class, $e->getPrevious());
                        self::assertSame('foreign_installation', $e->getPrevious()->getMessage());
                    }
                }
            }
        }
        // Fail-closed when billable_feed_allowed_installations is empty (default config).
        $emptyAllowApp = $this->bootDiApp($primaryCaller, readerMode: 'v2', ackMode: 'v2', allowedInstallations: []);
        try {
            $this->resolveRelay($emptyAllowApp)->window(self::SPACE_UUID, self::WINDOW_SEC);
            self::fail('Empty billable_feed_allowed_installations must fail closed.');
        } catch (LogicException $e) {
            self::assertInstanceOf(FeedAccessDenied::class, $e->getPrevious());
            self::assertSame('foreign_installation', $e->getPrevious()->getMessage());
        }

        // Legacy mode defense-in-depth also denies foreign installation without FeedScopeAuthorizer.
        $legacyForeign = $this->resolveRelay($this->bootDiApp($foreignCallers['foreign_installation'], readerMode: 'legacy', ackMode: 'legacy'));
        try {
            $legacyForeign->window(self::SPACE_UUID, self::WINDOW_SEC);
            self::fail('Legacy reader must deny foreign installation.');
        } catch (LogicException) {
            // expected
        }

        self::assertSame($acksBefore, $this->ackSnapshot(self::WINDOW_SEC));
        self::assertSame(
            $receiptsBefore,
            $this->workerDb()->table('entitlements.trf_delivery_receipts')
                ->where(['space_id' => self::SPACE_UUID, 'window_id' => self::WINDOW_SEC])->count(),
        );

        // In default v2 mode, acknowledge writes trf_delivery_receipts and position advances cleanly through real DI.
        $primaryAdapter = $this->resolveRelay($this->bootDiApp($primaryCaller, readerMode: 'v2', ackMode: 'v2'));
        self::assertSame('0', $primaryAdapter->position($window));
        $primaryAdapter->acknowledge($window, $line, 'q11-di-rcpt-1');
        self::assertSame('1', $primaryAdapter->position($window));
        self::assertNull($this->workerDb()->table('entitlements.trf_outbox')->where('id', $line->outboxId)->value('ack_receipt'));

        // Conflict on seq 2 MUST throw even when seq 1 is checked via legacy evidence.
        $legacyReader = $this->resolveRelay($this->bootDiApp($primaryCaller, readerMode: 'v2', ackMode: 'legacy'));
        $this->workerDb()->table('entitlements.trf_outbox')
            ->where('id', $l2['outbox_id'])
            ->update(['ack_conflicted' => true]);
        try {
            $legacyReader->position($window);
            self::fail('Conflicting seq 2 must throw even when seq 1 is unacked.');
        } catch (LogicException $e) {
            self::assertSame('Tariffler has conflicting delivery evidence.', $e->getMessage());
        }

        // Unsupported reader mode and non-V2 feed in v2 mode fail closed.
        $badMode = $this->resolveRelay($this->bootDiApp($primaryCaller, readerMode: 'unknown', ackMode: 'v2'));
        try {
            $badMode->window(self::SPACE_UUID, self::WINDOW_SEC);
            self::fail('Unsupported reader mode must fail.');
        } catch (InvalidArgumentException) {
            // expected
        }
        $nonV2Adapter = new BillableFeedRelayAdapter(
            $this->dbManager(),
            new ConfigRepository(['tariffler' => ['space_id' => self::SPACE_UUID, 'billable_feed_reader' => 'v2', 'billable_feed_allowed_installations' => [self::INSTALLATION]]]),
            new MockClock('2026-12-01T01:00:00Z'),
            $this->callerContext($primaryCaller),
            $this->createStub(BillableFeed::class),
            $this->createStub(BillableWindowClosure::class),
            new Ed25519WindowClosureVerifier($this->dbManager(), new JcsCanonicalizer()),
            (new ReflectionClass(BilliumUsageFactV2Ingester::class))->newInstanceWithoutConstructor(),
        );
        try {
            $nonV2Adapter->window(self::SPACE_UUID, self::WINDOW_SEC);
            self::fail('v2 mode without BillableFeedV2 must fail closed.');
        } catch (LogicException $e) {
            self::assertSame('BillableFeedV2 reader is required.', $e->getMessage());
        }
    }

    public function test_empty_window_and_101_line_page_boundary(): void
    {
        $this->seedWindow(self::WINDOW_EMPTY, 'M_EMPTY', '2026-11', $this->sellerRef(), 'test', $this->sourceRef());
        $this->setOutThrough(self::WINDOW_EMPTY, '0');
        $caller = $this->primaryCaller();
        $v2Adapter = $this->resolveRelay($this->bootDiApp($caller, readerMode: 'v2', ackMode: 'v2'));
        $legacyAdapter = $this->resolveRelay($this->bootDiApp($caller, readerMode: 'legacy', ackMode: 'legacy'));

        $emptyV2 = $v2Adapter->window(self::SPACE_UUID, self::WINDOW_EMPTY);
        $emptyLegacy = $legacyAdapter->window(self::SPACE_UUID, self::WINDOW_EMPTY);
        self::assertSame('0', $v2Adapter->position($emptyV2));
        self::assertSame('0', $legacyAdapter->position($emptyLegacy));
        self::assertSame([], $v2Adapter->poll($emptyV2, '0'));
        self::assertSame([], $legacyAdapter->poll($emptyLegacy, '0'));

        $this->seedWindow(self::WINDOW_PAGE, 'M_PAGE', '2026-11', $this->sellerRef(), 'test', $this->sourceRef());
        for ($i = 1; $i <= 101; $i++) {
            $this->seedOutboxLine(self::WINDOW_PAGE, (string) $i, (string) ($i * 10), "page-fact-{$i}");
        }
        $this->setOutThrough(self::WINDOW_PAGE, '101');
        $wPage = $v2Adapter->window(self::SPACE_UUID, self::WINDOW_PAGE);
        $p1 = $v2Adapter->poll($wPage, '0');
        self::assertCount(100, $p1);
        self::assertSame('1', $p1[0]['sequence']);
        self::assertSame('100', $p1[99]['sequence']);
        $p2 = $v2Adapter->poll($wPage, '100');
        self::assertCount(1, $p2);
        self::assertSame('101', $p2[0]['sequence']);
        self::assertSame([], $v2Adapter->poll($wPage, '101'));
    }

    private function bootEnvironment(): void
    {
        $host = $this->requiredEnv('FLEXCRM_DB_CONTROL_HOST');
        $port = $this->requiredEnv('FLEXCRM_DB_CONTROL_PORT');
        $database = $this->requiredEnv('FLEXCRM_DB_CONTROL_DATABASE');
        $workerPass = $this->requiredEnv('FLEXCRM_DB_PASSWORD_CP_WORKER');
        $ownerPass = $this->requiredEnv('FLEXCRM_DB_CONTROL_PASSWORD');

        $workerPdo = new PDO("pgsql:host={$host};port={$port};dbname={$database};connect_timeout=5", 'cp_worker', $workerPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            \Pdo\Pgsql::ATTR_DISABLE_PREPARES => true,
        ]);
        $workerPdo->exec('SET search_path = '.self::SEARCH_PATH);
        $this->workerDb = new PostgresConnection($workerPdo, $database, '', ['name' => 'control_plane', 'username' => 'cp_worker']);

        $directPdo = new PDO("pgsql:host={$host};port={$port};dbname={$database};connect_timeout=5", 'cp_worker', $workerPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            \Pdo\Pgsql::ATTR_DISABLE_PREPARES => true,
        ]);
        $directPdo->exec('SET search_path = '.self::SEARCH_PATH);
        $this->directDb = new PostgresConnection($directPdo, $database, '', ['name' => 'control_plane::direct', 'username' => 'cp_worker']);

        $ownerPdo = new PDO("pgsql:host={$host};port={$port};dbname={$database};connect_timeout=5", 'cp_migrator', $ownerPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            \Pdo\Pgsql::ATTR_DISABLE_PREPARES => true,
        ]);
        $ownerPdo->exec('SET ROLE cp_owner; SET search_path = '.self::SEARCH_PATH);
        $this->ownerDb = new PostgresConnection($ownerPdo, $database, '', ['name' => 'owner', 'username' => 'cp_migrator']);

        $app = new Application(dirname(__DIR__, 5));
        $app->instance('config', new ConfigRepository([
            'tariffler' => [
                'connection' => 'control_plane',
                'schema' => 'entitlements',
                'space_id' => self::SPACE_UUID,
                'billable_feed_reader' => 'v2',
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
                ],
            ],
        ]));
        $app->instance('db', $this->dbManager());
        $this->app = $app;
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        Config::swap($app->make('config'));
        DB::swap($app->make('db'));
    }

    private function dbManager(): DatabaseManager
    {
        $worker = $this->workerDb();
        $direct = $this->directDb ?? throw new LogicException('Direct connection not booted.');
        $manager = $this->createStub(DatabaseManager::class);
        $manager->method('connection')->willReturnCallback(static fn (?string $name = null): PostgresConnection => match ($name) {
            'control_plane::direct' => $direct,
            'central', 'control_plane', null => $worker,
            default => throw new InvalidArgumentException("Unexpected connection: {$name}"),
        });
        $manager->method('getConnections')->willReturn(['central' => $worker, 'control_plane' => $worker, 'control_plane::direct' => $direct]);

        return $manager;
    }

    private function workerDb(): PostgresConnection
    {
        return $this->workerDb ?? throw new LogicException('Worker connection not booted.');
    }

    private function ownerDb(): PostgresConnection
    {
        return $this->ownerDb ?? throw new LogicException('Owner connection not booted.');
    }

    private function streamStore(): StreamStore
    {
        return new StreamStore(new UsageStore(new QuotaStore(), new AuthorityHeads(), new CommandJournal()));
    }

    private function deliveryEvidence(): FlexCrmDeliveryEvidence
    {
        return new FlexCrmDeliveryEvidence(new CentralDatabase($this->dbManager()));
    }

    /** @param list<string>|null $allowedInstallations */
    private function bootDiApp(
        Caller $caller,
        string $readerMode,
        string $ackMode,
        ?array $allowedInstallations = null,
    ): Application {
        $database = $this->requiredEnv('FLEXCRM_DB_CONTROL_DATABASE');
        $app = new Application(dirname(__DIR__, 5).'/apps/central');
        $config = new ConfigRepository([
            'packman' => ['schema' => ['auto_load_migrations' => false]],
            'billium' => ['environment' => 'test', 'schema' => 'billing', 'connection' => 'billing'],
            'saas_billing' => ['process_ref' => 'q11-relay'],
            'tariffler' => [
                'connection' => 'control_plane',
                'schema' => 'entitlements',
                'auto_load_migrations' => false,
                'space_id' => self::SPACE_UUID,
                'billable_feed_reader' => $readerMode,
                'billable_feed_ack' => $ackMode,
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
        $app->instance(ClockInterface::class, new MockClock('2026-12-01T01:00:00Z'));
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
        $this->app = $app;

        return $app;
    }

    private function resolveRelay(Application $app): BillableFeedRelayAdapter
    {
        $relay = $app->make(UsageRelay::class);
        self::assertInstanceOf(BillableFeedRelayAdapter::class, $relay);

        return $relay;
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
        return new FeedScope(self::SPACE_UUID, $caller->installationRef, $this->sellerRef(), $caller->environment, $this->sourceRef());
    }

    private function sellerRef(): Ref
    {
        return new Ref('flexcrm', 'seller', self::SELLER);
    }

    private function sourceRef(): Ref
    {
        return new Ref('flexcrm', 'source', self::SOURCE);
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
            'space_key' => 'q11-space',
        ]);
    }

    private function seedWindow(string $id, string $partition, string $period, Ref $seller, string $env, Ref $source): void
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
            'seller_ref' => $seller->key(),
            'environment' => $env,
            'billium_source_ref' => $source->key(),
            'status' => 'open',
            'generation' => 1,
        ]);
    }

    /** @return array{outbox_id: string, out_seq: string, digest: string} */
    private function seedOutboxLine(string $windowId, string $seq, string $qty, string $fact): array
    {
        $db = $this->ownerDb();
        $snapshotId = (string) Str::uuid();
        $revisionId = (string) Str::uuid();
        $outboxId = (string) Str::uuid();
        $meterId = (string) Str::uuid();
        $lineKey = hash('sha256', 'q11:'.$windowId.':'.$fact);
        $worker = new Ref('flexcrm', 'source', 'worker');

        $db->table('entitlements.trf_meters')->insert([
            'space_id' => self::SPACE_UUID,
            'id' => $meterId,
            'meter_key' => 'tokens_'.$windowId.'_'.$fact,
            'version' => 'v1',
            'unit' => 'token',
            'scale' => 0,
            'aggregation' => 'additive',
            'dimension_schema' => '{}',
            'handler_id' => 'additive',
            'handler_version' => '1.0',
            'digest' => hash('sha256', 'meter:'.$windowId.':'.$fact),
        ]);
        $db->table('entitlements.trf_decision_snapshots')->insert([
            'space_id' => self::SPACE_UUID,
            'id' => $snapshotId,
            'format_version' => 1,
            'effective_at' => CatalogStore::timestamp($this->startsAt),
            'known_seq' => 1,
            'original_basis_ref' => (new Ref('flexcrm', 'basis', 'M1'))->key(),
            'period_ref' => '2026-11',
            'body' => CanonicalJson::encode((object) ['windows' => [['id' => $windowId]]]),
            'digest' => hash('sha256', 'snap:'.$windowId.':'.$fact),
        ]);
        $db->transaction(function () use ($db, $revisionId, $worker, $lineKey, $snapshotId, $meterId, $qty, $windowId, $fact): void {
            $db->table('entitlements.trf_usage_revisions')->insert([
                'space_id' => self::SPACE_UUID,
                'id' => $revisionId,
                'source_ref' => $worker->key(),
                'fact_id' => $lineKey,
                'revision' => 1,
                'snapshot_id' => $snapshotId,
                'meter_id' => $meterId,
                'unit' => 'token',
                'quantity' => $qty,
                'physical_breakdown' => '{}',
                'started_at' => CatalogStore::timestamp($this->startsAt),
                'ended_at' => CatalogStore::timestamp($this->startsAt->modify('+1 minute')),
                'evidence_ref' => (new Ref('flexcrm', 'evidence', $fact))->key(),
                'digest' => hash('sha256', 'rev:'.$windowId.':'.$fact),
                'result_body' => '{}',
            ]);
            $db->table('entitlements.trf_usage_allocations')->insert([
                'space_id' => self::SPACE_UUID,
                'id' => (string) Str::uuid(),
                'usage_revision_id' => $revisionId,
                'slice_key' => 'seed',
                'kind' => 'unresolved',
                'quantity' => $qty,
                'reason' => 'seed_for_outbox_test',
            ]);
        });
        $payload = CanonicalJson::encode((object) [
            'schema' => 'tariffler.billable-line.v1',
            'space' => self::SPACE_UUID,
            'window_id' => $windowId,
            'out_seq' => $seq,
            'line_key' => $lineKey,
            'fact_id' => $lineKey,
            'export_revision' => '1',
            'unit' => 'token',
            'meter' => 'tokens',
            'quantity' => $qty,
            'mapping_ref' => 'map-v1',
            'predecessor_digest' => null,
            'commercial_basis' => 'basis-1',
            'from' => CatalogStore::timestamp($this->startsAt),
            'until' => CatalogStore::timestamp($this->endsAt),
        ]);
        $digest = hash('sha256', $payload);
        $db->table('entitlements.trf_outbox')->insert([
            'space_id' => self::SPACE_UUID,
            'id' => $outboxId,
            'window_id' => $windowId,
            'out_seq' => $seq,
            'line_key' => $lineKey,
            'source_ref' => $worker->key(),
            'fact_id' => $lineKey,
            'export_revision' => '1',
            'usage_revision_id' => $revisionId,
            'mapping_ref' => 'map-v1',
            'quantity' => $qty,
            'payload' => $payload,
            'digest' => $digest,
        ]);

        return ['outbox_id' => $outboxId, 'out_seq' => $seq, 'digest' => $digest];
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
                'reason_ref' => (new Ref('flexcrm', 'reason', 'q11_seed'))->key(),
                'evidence_ref' => (new Ref('flexcrm', 'evidence', 'q11_seed'))->key(),
                'evidence_digest' => hash('sha256', 'q11:res:'.$alloc->id),
                'reviewer_ref' => (new Ref('flexcrm', 'actor', 'q11'))->key(),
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

    private function seedAck(string $outboxId, string $digest, string $receipt): void
    {
        $this->workerDb()->table('entitlements.trf_outbox')
            ->where('id', $outboxId)
            ->update(['ack_digest' => $digest, 'ack_receipt' => $receipt]);
    }

    /** @return list<array{out_seq: string, ack_digest: ?string, ack_receipt: ?string, ack_conflicted: bool}> */
    private function ackSnapshot(string $windowId): array
    {
        $rows = $this->workerDb()->table('entitlements.trf_outbox')
            ->where(['space_id' => self::SPACE_UUID, 'window_id' => $windowId])
            ->orderBy('out_seq')
            ->get(['out_seq', 'ack_digest', 'ack_receipt', 'ack_conflicted'])
            ->all();

        return array_values(array_map(static fn (object $r): array => [
            'out_seq' => (string) $r->out_seq,
            'ack_digest' => $r->ack_digest !== null ? (string) $r->ack_digest : null,
            'ack_receipt' => $r->ack_receipt !== null ? (string) $r->ack_receipt : null,
            'ack_conflicted' => (bool) $r->ack_conflicted,
        ], $rows));
    }

    /** @return array<string, mixed> */
    private function windowSnapshot(BillableWindow $window): array
    {
        return [
            'spaceId' => $window->spaceId,
            'id' => $window->id,
            'exportPartition' => $window->exportPartition,
            'periodRef' => $window->periodRef,
            'startsAt' => CatalogStore::timestamp($window->startsAt),
            'endsAt' => CatalogStore::timestamp($window->endsAt),
            'status' => $window->status,
            'generation' => $window->generation,
            'outThrough' => $window->outThrough,
            'seller' => $window->seller?->key(),
            'environment' => $window->environment,
            'billiumSource' => $window->billiumSource?->key(),
        ];
    }

    private function requiredEnv(string $name): string
    {
        $value = getenv($name);
        self::assertIsString($value, "Required env {$name}");

        return $value;
    }
}
