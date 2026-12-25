<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Tests\Feature;

use Billium\Contracts\Contracts\Codec;
use Billium\Core\Configuration\BilliumOptions;
use Billium\Core\Contracts\Runner\TransactionContext;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Database\RlsSessionContext;
use Billium\Core\Internal\Runner\DatabaseOperationRunner;
use Billium\Platform\Contracts\Installation\RootAdmission;
use Billium\Platform\Internal\Idempotency\DatabaseIdempotencyStore;
use Billium\Usage\Internal\Services\DatabaseSourceCompletenessIntake;
use Billium\Usage\Internal\Storage\AggregateStore;
use DateTimeImmutable;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Application\RelayBillableFeedHandler;
use FlexCrm\Modules\Billing\Contracts\UsageRelay;
use FlexCrm\Modules\Billing\Domain\UsageFactV2Mapper;
use FlexCrm\Modules\Billing\Infrastructure\BilliumRlsSessionBridge;
use FlexCrm\Modules\Billing\Infrastructure\SaasBillingServiceProvider;
use FlexCrm\Modules\Billing\Infrastructure\Usage\BillableFeedRelayAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Usage\BilliumUsageFactV2Ingester;
use FlexCrm\Modules\Billing\Infrastructure\Usage\Ed25519WindowClosureVerifier;
use FlexCrm\Modules\Entitlements\Contracts\BillableWindowClosure;
use FlexCrm\Modules\Entitlements\Infrastructure\Ed25519WindowClosureSigner;
use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsServiceProvider;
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
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Delivery\DatabaseDeliveryEvidence;
use Tariffler\Quotas\Delivery\DeliveryDigest;
use Tariffler\Quotas\Delivery\SealWindow;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageStore;
use Throwable;

/**
 * Q15a live PostgreSQL 19 integration tests (Z9, E3.4, E4.4, E5.2):
 * - Crash between observe() and checkpoint() for g1 with g2 already sealed and available
 * - Recovery re-reads Billium, reuses exact observation_id without re-submitting g1 observation, then delivers g2 linked to g1
 * - Crash between recordObservation() and recordCompleteness() recovers same observation_id and completes evidence
 * - Unconfirmed / missing / conflicting / cross-installation observation refuses checkpoint advancement
 * - Pre-commit rollback on cp_billable_feed_checkpoints and pause/resume rollback verification
 * - Same (space_id, window_id, generation) across two installations stays completely isolated
 * - Z9 / E3.4 (gap, empty, ack-missing), E4.4 (covered, empty, late), and E5.2 (source-sequence) with real Ed25519WindowClosureSigner in ack='v2'
 */
#[Group('postgres')]
final class BillableFeedRelayQ15aPostgresTest extends TestCase
{
    private const string SPACE_UUID = '01940000-0000-7000-8000-000000000151';

    private const string WINDOW_G1_G2 = '01940000-0000-7000-8000-000000000152';

    private const string WINDOW_INCOMPLETE = '01940000-0000-7000-8000-000000000153';

    private const string WINDOW_MULTI_INSTALL = '01940000-0000-7000-8000-000000000154';

    private const string WINDOW_GAP = '01940000-0000-7000-8000-000000000155';

    private const string WINDOW_EMPTY = '01940000-0000-7000-8000-000000000156';

    private const string WINDOW_COVERED = '01940000-0000-7000-8000-000000000157';

    private const string WINDOW_ACK_MISSING = '01940000-0000-7000-8000-000000000158';

    private const string WINDOW_NOV = '01940000-0000-7000-8000-000000000159';

    private const string WINDOW_DEC = '01940000-0000-7000-8000-00000000015a';

    private const string SELLER = 'seller-q15a';

    private const string INSTALLATION_A = 'install-q15a-primary';

    private const string INSTALLATION_B = 'install-q15a-foreign';

    private const string SOURCE = 'tariffler';

    private const string KEY_ID = 'flexcrm:ed25519:2026-12:q15a-test';

    private const string SEARCH_PATH = 'provisioning, identity, entitlements, billing, ai_metering, integration, ext, pg_temp';

    private ?PostgresConnection $workerDb = null;

    private ?PostgresConnection $billingDb = null;

    private ?PostgresConnection $directDb = null;

    private ?PostgresConnection $ownerDb = null;

    private ?Container $previousContainer = null;

    private ?string $keysDir = null;

    private DateTimeImmutable $startsAt;

    private DateTimeImmutable $endsAt;

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startsAt = new DateTimeImmutable('2026-10-01T00:00:00.000000Z');
        $this->endsAt = new DateTimeImmutable('2026-11-01T00:00:00.000000Z');
        $this->now = new DateTimeImmutable('2026-11-01T01:00:00.000000Z');
        $this->previousContainer = Container::getInstance();
        $this->bootEnvironment();
        $this->seedSpace();
        $this->seedSigningKey();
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
        if ($this->keysDir !== null && is_dir($this->keysDir)) {
            foreach (glob($this->keysDir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->keysDir);
        }
        $this->workerDb = null;
        $this->billingDb = null;
        $this->directDb = null;
        $this->ownerDb = null;
        $this->keysDir = null;
        if ($this->previousContainer !== null) {
            Container::setInstance($this->previousContainer);
        }
        Facade::clearResolvedInstances();
        parent::tearDown();
    }

    public function test_crash_between_observe_and_checkpoint_for_g1_with_g2_available_recovers_without_resubmit(): void
    {
        $caller = $this->caller(self::INSTALLATION_A);
        $app = $this->bootDiApp($caller, [self::INSTALLATION_A]);
        $relay = $this->resolveRelay($app);
        $handler = new RelayBillableFeedHandler($relay);
        $scope = $this->scope($caller);

        // Verify legacy direct UPDATE on trf_outbox is denied (42501).
        $this->seedWindow(self::WINDOW_G1_G2, 'M_G12', '2026-10');
        $l1 = $this->seedOutboxLine(self::WINDOW_G1_G2, '1', 'fact-g1', '1', '100', null);
        $this->setOutThrough(self::WINDOW_G1_G2, '1');
        $this->assertSqlState('42501', function () use ($l1): void {
            $this->workerDb()->table('entitlements.trf_outbox')
                ->where('id', $l1['outbox_id'])
                ->update(['ack_digest' => $l1['digest'], 'ack_receipt' => 'forbidden']);
        });

        // Acknowledge seq 1 in trf_delivery_receipts (v2) and seal g1.
        $win1 = $relay->window(self::SPACE_UUID, self::WINDOW_G1_G2);
        $line1 = $relay->poll($win1, '0')[0]['line'];
        self::assertInstanceOf(BillableLine::class, $line1);
        $relay->acknowledge($win1, $line1, 'billium-rcpt-g1');
        $this->resolveWindowAllocationsAndAttestEmptyInput(self::WINDOW_G1_G2, 1);
        $sealG1 = (new SealWindow($this->streamStore(), new DatabaseDeliveryEvidence($this->streamStore(), $scope)))
            ->seal(self::SPACE_UUID, self::WINDOW_G1_G2);
        self::assertNotNull($sealG1->manifest);
        self::assertSame(1, $sealG1->manifest->generation);
        self::assertSame('1', $sealG1->manifest->outThrough);

        // Simulate crash AFTER observe(g1) committed in Billium, right BEFORE cp_billable_feed_checkpoints INSERT commits.
        $dispatcher = new Dispatcher();
        $this->workerDb()->setEventDispatcher($dispatcher);
        $crashOnce = true;
        $dispatcher->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$crashOnce): void {
            if ($crashOnce && str_contains($event->sql, 'insert into "entitlements"."cp_billable_feed_checkpoints"')) {
                $crashOnce = false;
                throw new RuntimeException('simulated_crash_before_checkpoint_g1');
            }
        });
        try {
            $handler->handle(self::SPACE_UUID, self::WINDOW_G1_G2);
            self::fail('Expected simulated crash before checkpoint g1.');
        } catch (RuntimeException $e) {
            self::assertSame('simulated_crash_before_checkpoint_g1', $e->getMessage());
        } finally {
            $dispatcher->forget(QueryExecuted::class);
        }

        // Verify g1 observation + completeness committed, while checkpoint rolled back to empty.
        $obsG1Rows = $this->observationRows($caller, self::WINDOW_G1_G2);
        self::assertCount(1, $obsG1Rows);
        $obs1Id = (int) $obsG1Rows[0]->id;
        self::assertSame(1, $this->completenessCount($caller, $obs1Id));
        self::assertSame(0, $this->checkpointCount($caller, self::WINDOW_G1_G2));
        self::assertNull($this->workerDb()->table('entitlements.trf_outbox')->where('id', $l1['outbox_id'])->value('ack_receipt'));

        // Before restart, late revision arrives -> reopen window, deliver & ack seq 2, seal g2 (linked to g1).
        $this->reopenWindow(self::WINDOW_G1_G2);
        $this->seedOutboxLine(self::WINDOW_G1_G2, '2', 'fact-g1', '2', '250', $l1['digest'], $l1['revision_id'], $l1['revision_digest']);
        $this->setOutThrough(self::WINDOW_G1_G2, '2');
        $winOpen = $relay->window(self::SPACE_UUID, self::WINDOW_G1_G2);
        $page = $relay->poll($winOpen, '1');
        self::assertCount(1, $page);
        $line2 = $page[0]['line'];
        self::assertInstanceOf(BillableLine::class, $line2);
        $relay->acknowledge($winOpen, $line2, 'billium-rcpt-g2');
        $this->resolveWindowAllocationsAndAttestEmptyInput(self::WINDOW_G1_G2, 2);
        $sealG2 = (new SealWindow($this->streamStore(), new DatabaseDeliveryEvidence($this->streamStore(), $scope)))
            ->seal(self::SPACE_UUID, self::WINDOW_G1_G2);
        self::assertNotNull($sealG2->manifest);
        self::assertSame(2, $sealG2->manifest->generation);
        self::assertSame('2', $sealG2->manifest->outThrough);
        self::assertSame($sealG1->manifest->digest, $sealG2->manifest->priorDigest);

        // Track SQL writes to Billium observation & idempotency tables during g1 recovery.
        $billingDispatcher = new Dispatcher();
        $this->billingDb?->setEventDispatcher($billingDispatcher);
        $observationInserts = 0;
        $idempotencyInserts = 0;
        $billingDispatcher->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$observationInserts, &$idempotencyInserts): void {
            if (stripos($event->sql, 'insert into') !== false && str_contains($event->sql, 'billium_feed_observation_command')) {
                $observationInserts++;
            }
            if (stripos($event->sql, 'insert into') !== false && str_contains($event->sql, 'billium_idempotency_receipt')) {
                $idempotencyInserts++;
            }
        });

        try {
            // 1st restart run: recovers g1 checkpoint with exact obs1Id and ZERO Billium resubmissions; returns false since g2 remains.
            self::assertFalse($handler->handle(self::SPACE_UUID, self::WINDOW_G1_G2));
            self::assertSame(0, $observationInserts, 'Confirmed g1 observation must NOT be re-submitted to Billium.');
            self::assertSame(0, $idempotencyInserts, 'Confirmed g1 observation must NOT re-enter OperationRunner.');
            $cp1 = $this->checkpointRow($caller, self::WINDOW_G1_G2, 1);
            self::assertNotNull($cp1);
            self::assertSame('1', (string) $cp1->watermark);
            self::assertSame($obs1Id, (int) $cp1->observation_id);
            self::assertNull($this->checkpointRow($caller, self::WINDOW_G1_G2, 2));
            self::assertFalse($relay->completed($relay->window(self::SPACE_UUID, self::WINDOW_G1_G2)));

            // 2nd run: delivers g2 AFTER g1, linked via prior_manifest_digest === g1.digest; returns true.
            self::assertTrue($handler->handle(self::SPACE_UUID, self::WINDOW_G1_G2));
            self::assertSame(1, $observationInserts);
        } finally {
            $billingDispatcher->forget(QueryExecuted::class);
        }

        $obsRows = $this->observationRows($caller, self::WINDOW_G1_G2);
        self::assertCount(2, $obsRows);
        $obs1Payload = json_decode((string) $obsRows[0]->payload, true, flags: JSON_THROW_ON_ERROR);
        $obs2Payload = json_decode((string) $obsRows[1]->payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $obs1Payload['generation']);
        self::assertNull($obs1Payload['prior_manifest_digest']);
        self::assertSame(2, $obs2Payload['generation']);
        self::assertSame($obs1Payload['manifest_digest'], $obs2Payload['prior_manifest_digest']);
        self::assertSame($sealG1->manifest->digest, $obs1Payload['manifest_digest']);
        self::assertSame($sealG2->manifest->digest, $obs2Payload['manifest_digest']);

        $cp2 = $this->checkpointRow($caller, self::WINDOW_G1_G2, 2);
        self::assertNotNull($cp2);
        self::assertSame('2', (string) $cp2->watermark);
        self::assertSame((int) $obsRows[1]->id, (int) $cp2->observation_id);
        self::assertNotSame($obs1Id, (int) $cp2->observation_id);
        self::assertTrue($relay->completed($relay->window(self::SPACE_UUID, self::WINDOW_G1_G2)));

        // 3rd run: idempotent no-op.
        self::assertTrue($handler->handle(self::SPACE_UUID, self::WINDOW_G1_G2));
        self::assertCount(2, $this->observationRows($caller, self::WINDOW_G1_G2));
        self::assertSame(2, $this->checkpointCount($caller, self::WINDOW_G1_G2));
    }

    public function test_incomplete_and_unconfirmed_observations_refuse_checkpoint_and_recover_same_id(): void
    {
        $caller = $this->caller(self::INSTALLATION_A);
        $app = $this->bootDiApp($caller, [self::INSTALLATION_A]);
        $relay = $this->resolveRelay($app);
        $scope = $this->scope($caller);

        $this->seedWindow(self::WINDOW_INCOMPLETE, 'M_INC', '2026-10');
        $l1 = $this->seedOutboxLine(self::WINDOW_INCOMPLETE, '1', 'fact-inc', '1', '50', null);
        $this->setOutThrough(self::WINDOW_INCOMPLETE, '1');
        $win = $relay->window(self::SPACE_UUID, self::WINDOW_INCOMPLETE);
        $line = $relay->poll($win, '0')[0]['line'];
        self::assertInstanceOf(BillableLine::class, $line);
        $relay->acknowledge($win, $line, 'rcpt-inc-1');
        $this->resolveWindowAllocationsAndAttestEmptyInput(self::WINDOW_INCOMPLETE, 1);
        $sealed = (new SealWindow($this->streamStore(), new DatabaseDeliveryEvidence($this->streamStore(), $scope)))
            ->seal(self::SPACE_UUID, self::WINDOW_INCOMPLETE);
        self::assertNotNull($sealed->manifest);

        // Unconfirmed / nonexistent observation refuses checkpoint advancement.
        try {
            $relay->checkpoint($win, ['observation_id' => 99999999, 'generation' => 1, 'watermark' => '1']);
            self::fail('Checkpoint must reject unconfirmed observation.');
        } catch (LogicException) {
            // expected
        }
        try {
            $relay->checkpoint($win, ['observation_id' => 0, 'generation' => 1, 'watermark' => '1']);
            self::fail('Checkpoint must reject invalid observation_id=0.');
        } catch (InvalidArgumentException) {
            // expected
        }
        self::assertSame(0, $this->checkpointCount($caller, self::WINDOW_INCOMPLETE));

        // Simulate crash inside ingester->observe() AFTER recordObservation() committed, BEFORE recordCompleteness().
        $winSealed = $relay->window(self::SPACE_UUID, self::WINDOW_INCOMPLETE);
        $closure = $relay->closure($winSealed);
        self::assertNotNull($closure);

        $billingDispatcher = new Dispatcher();
        $this->billingDb?->setEventDispatcher($billingDispatcher);
        $crashCompletenessOnce = true;
        $billingDispatcher->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$crashCompletenessOnce): void {
            if ($crashCompletenessOnce && stripos($event->sql, 'insert into') !== false && str_contains($event->sql, 'billium_usage_source_completeness')) {
                $crashCompletenessOnce = false;
                throw new RuntimeException('simulated_crash_before_completeness');
            }
        });
        try {
            $relay->observe($winSealed, $closure, '1');
            self::fail('Expected simulated crash before completeness insert.');
        } catch (RuntimeException $e) {
            self::assertSame('simulated_crash_before_completeness', $e->getMessage());
        } finally {
            $billingDispatcher->forget(QueryExecuted::class);
        }

        $obsRows = $this->observationRows($caller, self::WINDOW_INCOMPLETE);
        self::assertCount(1, $obsRows);
        $obs1Id = (int) $obsRows[0]->id;
        self::assertSame(0, $this->completenessCount($caller, $obs1Id));

        // Direct checkpoint while completeness is missing MUST fail closed.
        try {
            $relay->checkpoint($winSealed, ['observation_id' => $obs1Id, 'generation' => 1, 'watermark' => '1']);
            self::fail('Checkpoint must refuse observation without completeness evidence.');
        } catch (LogicException) {
            // expected
        }
        self::assertSame(0, $this->checkpointCount($caller, self::WINDOW_INCOMPLETE));

        // Retry observe() replays the exact same observation_id and fills the missing completeness row.
        $receipt = $relay->observe($winSealed, $closure, '1');
        self::assertSame($obs1Id, $receipt['observation_id']);
        self::assertCount(1, $this->observationRows($caller, self::WINDOW_INCOMPLETE));
        self::assertSame(1, $this->completenessCount($caller, $obs1Id));

        // Checkpoint for g2 before g1 is missing -> rejected.
        try {
            $relay->checkpoint($winSealed, ['observation_id' => $obs1Id, 'generation' => 2, 'watermark' => '1']);
            self::fail('Checkpoint for missing g2 manifest must fail.');
        } catch (LogicException) {
            // expected
        }

        // Now checkpoint g1 succeeds.
        $relay->checkpoint($winSealed, $receipt);
        self::assertSame(1, $this->checkpointCount($caller, self::WINDOW_INCOMPLETE));
        self::assertSame($obs1Id, (int) $this->checkpointRow($caller, self::WINDOW_INCOMPLETE, 1)?->observation_id);

        // Tampered checkpoint conflict (different observation_id for committed g1) fails closed and preserves original.
        try {
            $relay->checkpoint($winSealed, ['observation_id' => $obs1Id + 1, 'generation' => 1, 'watermark' => '1']);
            self::fail('Conflicting checkpoint must fail.');
        } catch (LogicException) {
            // expected
        }
        self::assertSame($obs1Id, (int) $this->checkpointRow($caller, self::WINDOW_INCOMPLETE, 1)?->observation_id);
        self::assertNotNull($l1['outbox_id']);
    }

    public function test_same_window_and_generation_across_installations_are_isolated(): void
    {
        $callerA = $this->caller(self::INSTALLATION_A);
        $callerB = $this->caller(self::INSTALLATION_B);
        $relayA = $this->resolveRelay($this->bootDiApp($callerA, [self::INSTALLATION_A, self::INSTALLATION_B]));
        $relayB = $this->resolveRelay($this->bootDiApp($callerB, [self::INSTALLATION_A, self::INSTALLATION_B]));

        $this->seedWindow(self::WINDOW_MULTI_INSTALL, 'M_MI', '2026-10');
        $this->seedOutboxLine(self::WINDOW_MULTI_INSTALL, '1', 'fact-mi', '1', '75', null);
        $this->setOutThrough(self::WINDOW_MULTI_INSTALL, '1');

        // Both installations acknowledge their own scoped receipt and observe the same window/generation=1.
        $winA = $relayA->window(self::SPACE_UUID, self::WINDOW_MULTI_INSTALL);
        $lineA = $relayA->poll($winA, '0')[0]['line'];
        self::assertInstanceOf(BillableLine::class, $lineA);
        $relayA->acknowledge($winA, $lineA, 'rcpt-install-a');

        $winB = $relayB->window(self::SPACE_UUID, self::WINDOW_MULTI_INSTALL);
        $lineB = $relayB->poll($winB, '0')[0]['line'];
        self::assertInstanceOf(BillableLine::class, $lineB);
        $relayB->acknowledge($winB, $lineB, 'rcpt-install-b');

        $this->resolveWindowAllocationsAndAttestEmptyInput(self::WINDOW_MULTI_INSTALL, 1);
        $seal = (new SealWindow($this->streamStore(), new DatabaseDeliveryEvidence($this->streamStore(), $this->scope($callerA))))
            ->seal(self::SPACE_UUID, self::WINDOW_MULTI_INSTALL);
        self::assertNotNull($seal->manifest);

        // Installation A completes g1.
        $winASealed = $relayA->window(self::SPACE_UUID, self::WINDOW_MULTI_INSTALL);
        $closureA = $relayA->closure($winASealed);
        self::assertNotNull($closureA);
        $receiptA = $relayA->observe($winASealed, $closureA, '1');
        $relayA->checkpoint($winASealed, $receiptA);
        self::assertSame(1, $this->checkpointCount($callerA, self::WINDOW_MULTI_INSTALL));
        self::assertSame(0, $this->checkpointCount($callerB, self::WINDOW_MULTI_INSTALL));

        // Installation B cannot reuse Installation A's observation_id.
        $winBSealed = $relayB->window(self::SPACE_UUID, self::WINDOW_MULTI_INSTALL);
        try {
            $relayB->checkpoint($winBSealed, $receiptA);
            self::fail('Foreign installation observation_id must be rejected.');
        } catch (LogicException) {
            // expected
        }
        self::assertSame(0, $this->checkpointCount($callerB, self::WINDOW_MULTI_INSTALL));
        self::assertSame($receiptA['observation_id'], (int) $this->checkpointRow($callerA, self::WINDOW_MULTI_INSTALL, 1)?->observation_id);

        // Installation B observes & checkpoints independently with its own observation_id.
        $closureB = $relayB->closure($winBSealed);
        self::assertNotNull($closureB);
        $receiptB = $relayB->observe($winBSealed, $closureB, '1');
        self::assertNotSame($receiptA['observation_id'], $receiptB['observation_id']);
        $relayB->checkpoint($winBSealed, $receiptB);

        self::assertSame(1, $this->checkpointCount($callerA, self::WINDOW_MULTI_INSTALL));
        self::assertSame(1, $this->checkpointCount($callerB, self::WINDOW_MULTI_INSTALL));
        self::assertSame($receiptA['observation_id'], (int) $this->checkpointRow($callerA, self::WINDOW_MULTI_INSTALL, 1)?->observation_id);
        self::assertSame($receiptB['observation_id'], (int) $this->checkpointRow($callerB, self::WINDOW_MULTI_INSTALL, 1)?->observation_id);
    }

    public function test_z9_e34_gap_empty_covered_ack_missing_and_e44_late(): void
    {
        $caller = $this->caller(self::INSTALLATION_A);
        $relay = $this->resolveRelay($this->bootDiApp($caller, [self::INSTALLATION_A]));
        $handler = new RelayBillableFeedHandler($relay);
        $scope = $this->scope($caller);
        $store = $this->streamStore();
        $evidence = new DatabaseDeliveryEvidence($store, $scope);
        $sealer = new SealWindow($store, $evidence);
        $inputSource = new Ref('flexcrm', 'source', 'worker');

        // E3.4/gap: attested 1..3, only 1 and 3 received -> blocked until 2 restored.
        $this->seedWindow(self::WINDOW_GAP, 'M_GAP', '2026-10');
        $this->seedGapFixture(self::WINDOW_GAP, $inputSource, includeSeq2: false);
        $blockedGap = $sealer->seal(self::SPACE_UUID, self::WINDOW_GAP);
        self::assertNull($blockedGap->manifest);
        self::assertSame('source_input_gap', $blockedGap->reason);
        self::assertSame(0, $this->checkpointCount($caller, self::WINDOW_GAP));

        $this->insertInputSeq2(self::WINDOW_GAP, $inputSource);
        $sealedGap = $sealer->seal(self::SPACE_UUID, self::WINDOW_GAP);
        self::assertNotNull($sealedGap->manifest);
        $gapPayload = json_decode($sealedGap->manifest->payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('3', $gapPayload['input_count']);
        self::assertTrue($handler->handle(self::SPACE_UUID, self::WINDOW_GAP));
        self::assertSame(1, $this->checkpointCount($caller, self::WINDOW_GAP));

        // E3.4/empty vs E4.4/covered: both seal with 1 zero-billable manifest, different input_count (0 vs 1) and different digests.
        $this->seedWindow(self::WINDOW_EMPTY, 'M_EMP', '2026-10');
        $this->resolveWindowAllocationsAndAttestEmptyInput(self::WINDOW_EMPTY, 1);
        $sealedEmpty = $sealer->seal(self::SPACE_UUID, self::WINDOW_EMPTY);
        self::assertNotNull($sealedEmpty->manifest);
        self::assertTrue($sealedEmpty->manifest->zeroBillable);
        $emptyPayload = json_decode($sealedEmpty->manifest->payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('0', $emptyPayload['input_count']);
        self::assertTrue($handler->handle(self::SPACE_UUID, self::WINDOW_EMPTY));

        $this->seedWindow(self::WINDOW_COVERED, 'M_COV', '2026-10');
        $this->seedCoveredSingleInput(self::WINDOW_COVERED, $inputSource);
        $sealedCovered = $sealer->seal(self::SPACE_UUID, self::WINDOW_COVERED);
        self::assertNotNull($sealedCovered->manifest);
        self::assertTrue($sealedCovered->manifest->zeroBillable);
        $coveredPayload = json_decode($sealedCovered->manifest->payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('1', $coveredPayload['input_count']);
        self::assertNotSame($sealedEmpty->manifest->digest, $sealedCovered->manifest->digest);

        // E4.4/late: crash between observe(g1 covered) and checkpoint(g1), then late billable fact seals g2 (linked to g1).
        $winCov = $relay->window(self::SPACE_UUID, self::WINDOW_COVERED);
        $closureCov1 = $relay->closure($winCov);
        self::assertNotNull($closureCov1);
        $obsCov1 = $relay->observe($winCov, $closureCov1, '0');
        self::assertSame('0', $obsCov1['watermark']);
        self::assertSame(0, $this->checkpointCount($caller, self::WINDOW_COVERED));

        $this->reopenWindow(self::WINDOW_COVERED);
        $lateLine = $this->seedOutboxLine(self::WINDOW_COVERED, '1', 'fact-late', '1', '80', null);
        $this->setOutThrough(self::WINDOW_COVERED, '1');
        $winCovOpen = $relay->window(self::SPACE_UUID, self::WINDOW_COVERED);
        $lateObj = $relay->poll($winCovOpen, '0')[0]['line'];
        self::assertInstanceOf(BillableLine::class, $lateObj);
        $relay->acknowledge($winCovOpen, $lateObj, 'rcpt-late-1');
        $this->resolveWindowAllocations(self::WINDOW_COVERED);
        $this->ownerDb()->table('entitlements.trf_source_attestations')->insert([
            'space_id' => self::SPACE_UUID,
            'window_id' => self::WINDOW_COVERED,
            'input_partition' => 'input-'.self::WINDOW_COVERED,
            'source_ref' => $inputSource->key(),
            'generation' => 2,
            'first_seq' => '1',
            'last_seq' => '1',
            'count' => '1',
            'digest' => DeliveryDigest::pairs([['1', hash('sha256', 'covered-input:'.self::WINDOW_COVERED.':1')]]),
            'watermark' => CatalogStore::timestamp($this->endsAt),
        ]);
        $sealedCov2 = $sealer->seal(self::SPACE_UUID, self::WINDOW_COVERED);
        self::assertNotNull($sealedCov2->manifest);
        self::assertSame(2, $sealedCov2->manifest->generation);
        self::assertSame($sealedCovered->manifest->digest, $sealedCov2->manifest->priorDigest);
        self::assertSame('1', $sealedCov2->manifest->outThrough);

        // Restart recovers g1 covered checkpoint (same obs id), then delivers g2 linked to g1.
        self::assertFalse($handler->handle(self::SPACE_UUID, self::WINDOW_COVERED));
        self::assertSame($obsCov1['observation_id'], (int) $this->checkpointRow($caller, self::WINDOW_COVERED, 1)?->observation_id);
        self::assertTrue($handler->handle(self::SPACE_UUID, self::WINDOW_COVERED));
        $covObs = $this->observationRows($caller, self::WINDOW_COVERED);
        self::assertCount(2, $covObs);
        $covObs2 = json_decode((string) $covObs[1]->payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($sealedCovered->manifest->digest, $covObs2['prior_manifest_digest']);
        self::assertNotNull($lateLine['outbox_id']);

        // E3.4/ack-missing: out_through=2, only seq 1 acked -> blocked until seq 2 acked.
        $this->seedWindow(self::WINDOW_ACK_MISSING, 'M_ACK', '2026-10');
        $this->seedOutboxLine(self::WINDOW_ACK_MISSING, '1', 'fact-ack-1', '1', '10', null);
        $this->seedOutboxLine(self::WINDOW_ACK_MISSING, '2', 'fact-ack-2', '1', '20', null);
        $this->setOutThrough(self::WINDOW_ACK_MISSING, '2');
        $this->resolveWindowAllocationsAndAttestEmptyInput(self::WINDOW_ACK_MISSING, 1);

        $winAck = $relay->window(self::SPACE_UUID, self::WINDOW_ACK_MISSING);
        $ackPage = $relay->poll($winAck, '0');
        self::assertCount(2, $ackPage);
        $relay->acknowledge($winAck, $ackPage[0]['line'], 'rcpt-ack-1');
        self::assertSame('1', $relay->position($winAck));
        self::assertNull($relay->closure($winAck));
        $blockedAck = $sealer->seal(self::SPACE_UUID, self::WINDOW_ACK_MISSING);
        self::assertNull($blockedAck->manifest);
        self::assertSame('delivery_ack_missing', $blockedAck->reason);

        $relay->acknowledge($winAck, $ackPage[1]['line'], 'rcpt-ack-2');
        self::assertSame('2', $relay->position($winAck));
        self::assertTrue($handler->handle(self::SPACE_UUID, self::WINDOW_ACK_MISSING));
        self::assertSame(1, $this->checkpointCount($caller, self::WINDOW_ACK_MISSING));
    }

    public function test_e52_source_sequence_and_pause_resume_rollback(): void
    {
        $caller = $this->caller(self::INSTALLATION_A);
        $relay = $this->resolveRelay($this->bootDiApp($caller, [self::INSTALLATION_A]));
        $handler = new RelayBillableFeedHandler($relay);
        $sealer = new SealWindow($this->streamStore(), new DatabaseDeliveryEvidence($this->streamStore(), $this->scope($caller)));

        $this->seedWindow(self::WINDOW_NOV, 'M_NOV', '2026-11');
        $this->resolveWindowAllocationsAndAttestEmptyInput(self::WINDOW_NOV, 1);
        self::assertNotNull($sealer->seal(self::SPACE_UUID, self::WINDOW_NOV)->manifest);

        $this->seedWindow(self::WINDOW_DEC, 'M_DEC', '2026-12');
        $this->resolveWindowAllocationsAndAttestEmptyInput(self::WINDOW_DEC, 1);
        self::assertNotNull($sealer->seal(self::SPACE_UUID, self::WINDOW_DEC)->manifest);

        // Observe nov, pause before checkpoint (no local checkpoint committed yet).
        $winNov = $relay->window(self::SPACE_UUID, self::WINDOW_NOV);
        $closureNov = $relay->closure($winNov);
        self::assertNotNull($closureNov);
        $receiptNov = $relay->observe($winNov, $closureNov, '0');
        self::assertSame(0, $this->checkpointCount($caller, self::WINDOW_NOV));

        // Complete dec -> gets a distinct higher evidence_seq.
        self::assertTrue($handler->handle(self::SPACE_UUID, self::WINDOW_DEC));
        $cpDec = $this->checkpointRow($caller, self::WINDOW_DEC, 1);
        self::assertNotNull($cpDec);
        self::assertGreaterThan($receiptNov['observation_id'], (int) $cpDec->observation_id);

        $completenessBeforeResume = $this->totalCompletenessCount($caller);
        // Resume nov -> recovers exact same evidence_seq with zero new numbers.
        self::assertTrue($handler->handle(self::SPACE_UUID, self::WINDOW_NOV));
        self::assertSame($completenessBeforeResume, $this->totalCompletenessCount($caller));
        self::assertSame($receiptNov['observation_id'], (int) $this->checkpointRow($caller, self::WINDOW_NOV, 1)?->observation_id);
        self::assertNotSame((int) $cpDec->observation_id, (int) $this->checkpointRow($caller, self::WINDOW_NOV, 1)?->observation_id);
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
            private static function rewrite(string $query): string
            {
                return str_replace(['public.billium_', 'public."billium_'], ['billing.billium_', 'billing."billium_'], $query);
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                return parent::select(self::rewrite($query), $bindings, $useReadPdo, $fetchUsing);
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                return parent::selectOne(self::rewrite($query), $bindings, $useReadPdo);
            }

            public function statement($query, $bindings = []): bool
            {
                return parent::statement(self::rewrite($query), $bindings);
            }

            public function insert($query, $bindings = []): bool
            {
                return parent::insert(self::rewrite($query), $bindings);
            }

            public function update($query, $bindings = []): int
            {
                return parent::update(self::rewrite($query), $bindings);
            }
        };
        $ownerPdo = $connect('cp_migrator', $ownerPass, self::SEARCH_PATH);
        $ownerPdo->exec('SET ROLE cp_owner');
        $this->ownerDb = new PostgresConnection($ownerPdo, $database, '', ['name' => 'owner', 'username' => 'cp_migrator']);
    }

    private function seedSigningKey(): void
    {
        $seed = hash('sha256', 'q15a-ed25519-test-seed', true);
        $pair = sodium_crypto_sign_seed_keypair($seed);
        $publicKeyHex = bin2hex(sodium_crypto_sign_publickey($pair));
        $dir = sys_get_temp_dir().'/q15a-keys-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($dir, 0700));
        file_put_contents($dir.'/keys.json', json_encode([
            'active' => self::KEY_ID,
            'keys' => [self::KEY_ID => base64_encode($seed)],
        ], JSON_THROW_ON_ERROR));
        $this->keysDir = $dir;

        $this->ownerDb()->table('entitlements.cp_signing_keys')->insertOrIgnore([
            'key_id' => self::KEY_ID,
            'purpose' => 'billable_feed',
            'status' => 'active',
            'public_key_hex' => $publicKeyHex,
            'secret_ref' => 'secret://q15a-test',
            'activated_at' => '2026-09-01T00:00:00Z',
        ]);
    }

    /** @param list<string> $allowedInstallations */
    private function bootDiApp(Caller $caller, array $allowedInstallations): Application
    {
        $database = $this->requiredEnv('FLEXCRM_DB_CONTROL_DATABASE');
        $app = new Application(dirname(__DIR__, 5).'/apps/central');
        $config = new ConfigRepository([
            'packman' => ['schema' => ['auto_load_migrations' => false]],
            'billium' => ['environment' => 'test', 'schema' => 'billing', 'connection' => 'billing'],
            'saas_billing' => ['process_ref' => 'q15a-relay'],
            'tariffler' => [
                'connection' => 'control_plane',
                'schema' => 'entitlements',
                'auto_load_migrations' => false,
                'space_id' => self::SPACE_UUID,
                'billable_feed_reader' => 'v2',
                'billable_feed_ack' => 'v2',
                'billable_feed_ack_v2_stopped' => false,
                'billable_feed_allowed_installations' => $allowedInstallations,
                'billable_feed_keys_dir' => $this->keysDir,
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

        $app->register(EntitlementsServiceProvider::class);
        $app->register(SaasBillingServiceProvider::class);

        $callers = $this->callerContext($caller);
        $app->instance(ClockInterface::class, new MockClock($this->now->format('Y-m-d\TH:i:s\Z')));
        $app->instance(CallerContext::class, $callers);

        $runner = $this->makeRunner($caller);
        $options = new BilliumOptions(connection: 'billing');
        $ingester = new BilliumUsageFactV2Ingester(
            $dbManager,
            $runner,
            $callers,
            $options,
            new BilliumRlsSessionBridge($dbManager, $callers, 'test'),
            new JcsCanonicalizer(),
            new UsageFactV2Mapper(),
            new DatabaseSourceCompletenessIntake($runner, $callers, new AggregateStore($dbManager, $callers, $options)),
        );
        $app->instance(BilliumUsageFactV2Ingester::class, $ingester);

        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        Config::swap($config);
        DB::swap($dbManager);

        // Ensure real Ed25519WindowClosureSigner and verifier are resolved from DI.
        self::assertInstanceOf(Ed25519WindowClosureSigner::class, $app->make(BillableWindowClosure::class));
        self::assertInstanceOf(Ed25519WindowClosureVerifier::class, $app->make(Ed25519WindowClosureVerifier::class));

        return $app;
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

        return new DatabaseOperationRunner(
            $billing,
            static fn (): CallerContext => $callers,
            new DatabaseIdempotencyStore($billing, 1000),
            $admission,
        );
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

    private function caller(string $installation): Caller
    {
        return new Caller(self::SELLER, 'test', $installation, 'worker', [self::SOURCE], ['saas-billing']);
    }

    private function scope(Caller $caller): FeedScope
    {
        return new FeedScope(
            self::SPACE_UUID,
            $caller->installationRef,
            new Ref('flexcrm', 'seller', self::SELLER),
            $caller->environment,
            new Ref('flexcrm', 'source', self::SOURCE),
        );
    }

    private function revokeLegacyOutboxUpdate(): void
    {
        $this->ownerDb()->statement('REVOKE UPDATE (ack_digest, ack_receipt, ack_conflicted) ON entitlements.trf_outbox FROM cp_worker');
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
            'space_key' => 'q15a-space',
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

    private function reopenWindow(string $windowId): void
    {
        $this->ownerDb()->table('entitlements.trf_stream_windows')
            ->where(['space_id' => self::SPACE_UUID, 'id' => $windowId])
            ->update(['status' => 'open', 'dirty' => false]);
    }

    /** @return array{outbox_id: string, out_seq: string, digest: string, revision_id: string, revision_digest: string} */
    private function seedOutboxLine(
        string $windowId,
        string $seq,
        string $factId,
        string $exportRevision,
        string $quantity,
        ?string $predecessorDigest,
        ?string $predecessorRevisionId = null,
        ?string $predecessorRevisionDigest = null,
    ): array {
        $db = $this->ownerDb();
        $snapshotId = (string) Str::uuid();
        $revisionId = (string) Str::uuid();
        $revisionDigest = hash('sha256', 'rev:'.$windowId.':'.$factId.':'.$exportRevision);
        $outboxId = (string) Str::uuid();
        $meterId = (string) Str::uuid();
        $worker = new Ref('flexcrm', 'source', 'worker');

        $db->table('entitlements.trf_meters')->insert([
            'space_id' => self::SPACE_UUID,
            'id' => $meterId,
            'meter_key' => 'ai_credits_'.$windowId.'_'.$factId.'_r'.$exportRevision,
            'version' => 'v1',
            'unit' => 'credit',
            'scale' => 0,
            'aggregation' => 'additive',
            'dimension_schema' => '{}',
            'handler_id' => 'additive',
            'handler_version' => '1.0',
            'digest' => hash('sha256', 'meter:'.$windowId.':'.$factId.':'.$exportRevision),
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
            'digest' => hash('sha256', 'snap:'.$windowId.':'.$factId.':'.$exportRevision),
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
                'evidence_ref' => (new Ref('flexcrm', 'evidence', $factId.'-r'.$exportRevision.'-'.Str::uuid()))->key(),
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
                'reason' => 'seed_for_q15a_test',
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

    private function resolveWindowAllocations(string $windowId): void
    {
        $db = $this->ownerDb();
        $allocs = $db->table('entitlements.trf_usage_allocations as a')
            ->join('entitlements.trf_usage_revisions as r', static function ($join): void {
                $join->on('r.space_id', '=', 'a.space_id')->on('r.id', '=', 'a.usage_revision_id');
            })
            ->join('entitlements.trf_decision_snapshots as s', static function ($join): void {
                $join->on('s.space_id', '=', 'r.space_id')->on('s.id', '=', 'r.snapshot_id');
            })
            ->leftJoin('entitlements.trf_resolutions as res', static function ($join): void {
                $join->on('res.space_id', '=', 'a.space_id')->on('res.allocation_id', '=', 'a.id');
            })
            ->where('a.space_id', self::SPACE_UUID)
            ->whereNull('res.id')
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
                'reason_ref' => (new Ref('flexcrm', 'reason', 'q15a_seed'))->key(),
                'evidence_ref' => (new Ref('flexcrm', 'evidence', 'q15a_seed'))->key(),
                'evidence_digest' => hash('sha256', 'q15a:res:'.$alloc->id),
                'reviewer_ref' => (new Ref('flexcrm', 'actor', 'q15a'))->key(),
            ]);
        }
    }

    private function resolveWindowAllocationsAndAttestEmptyInput(string $windowId, int $generation): void
    {
        $db = $this->ownerDb();
        $this->resolveWindowAllocations($windowId);
        $source = (new Ref('flexcrm', 'source', 'worker'))->key();
        $partition = 'input-'.$windowId;
        $db->table('entitlements.trf_window_sources')->insertOrIgnore([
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
            'generation' => $generation,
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

    private function seedGapFixture(string $windowId, Ref $source, bool $includeSeq2): void
    {
        $db = $this->ownerDb();
        $partition = 'input-'.$windowId;
        $db->table('entitlements.trf_window_sources')->insert([
            'space_id' => self::SPACE_UUID,
            'window_id' => $windowId,
            'input_partition' => $partition,
            'source_ref' => $source->key(),
        ]);
        $pairs = [];
        foreach ([1, 2, 3] as $seq) {
            $digest = hash('sha256', 'gap-input:'.$windowId.':'.$seq);
            $pairs[] = [(string) $seq, $digest];
            if ($seq !== 2 || $includeSeq2) {
                $db->table('entitlements.trf_source_inputs')->insert([
                    'space_id' => self::SPACE_UUID,
                    'window_id' => $windowId,
                    'input_partition' => $partition,
                    'source_ref' => $source->key(),
                    'source_seq' => (string) $seq,
                    'input_digest' => $digest,
                    'outcome' => 'covered',
                ]);
            }
        }
        $db->table('entitlements.trf_source_attestations')->insert([
            'space_id' => self::SPACE_UUID,
            'window_id' => $windowId,
            'input_partition' => $partition,
            'source_ref' => $source->key(),
            'generation' => 1,
            'first_seq' => '1',
            'last_seq' => '3',
            'count' => '3',
            'digest' => DeliveryDigest::pairs($pairs),
            'watermark' => CatalogStore::timestamp($this->endsAt),
        ]);
        $db->table('entitlements.trf_stream_windows')
            ->where(['space_id' => self::SPACE_UUID, 'id' => $windowId])
            ->update(['required_inputs' => json_encode([$partition => json_decode($source->key(), true, flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR)]);
    }

    private function insertInputSeq2(string $windowId, Ref $source): void
    {
        $this->ownerDb()->table('entitlements.trf_source_inputs')->insert([
            'space_id' => self::SPACE_UUID,
            'window_id' => $windowId,
            'input_partition' => 'input-'.$windowId,
            'source_ref' => $source->key(),
            'source_seq' => '2',
            'input_digest' => hash('sha256', 'gap-input:'.$windowId.':2'),
            'outcome' => 'covered',
        ]);
    }

    private function seedCoveredSingleInput(string $windowId, Ref $source): void
    {
        $db = $this->ownerDb();
        $partition = 'input-'.$windowId;
        $digest = hash('sha256', 'covered-input:'.$windowId.':1');
        $db->table('entitlements.trf_window_sources')->insert([
            'space_id' => self::SPACE_UUID,
            'window_id' => $windowId,
            'input_partition' => $partition,
            'source_ref' => $source->key(),
        ]);
        $db->table('entitlements.trf_source_inputs')->insert([
            'space_id' => self::SPACE_UUID,
            'window_id' => $windowId,
            'input_partition' => $partition,
            'source_ref' => $source->key(),
            'source_seq' => '1',
            'input_digest' => $digest,
            'outcome' => 'covered',
        ]);
        $db->table('entitlements.trf_source_attestations')->insert([
            'space_id' => self::SPACE_UUID,
            'window_id' => $windowId,
            'input_partition' => $partition,
            'source_ref' => $source->key(),
            'generation' => 1,
            'first_seq' => '1',
            'last_seq' => '1',
            'count' => '1',
            'digest' => DeliveryDigest::pairs([['1', $digest]]),
            'watermark' => CatalogStore::timestamp($this->endsAt),
        ]);
        $db->table('entitlements.trf_stream_windows')
            ->where(['space_id' => self::SPACE_UUID, 'id' => $windowId])
            ->update(['required_inputs' => json_encode([$partition => json_decode($source->key(), true, flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR)]);
    }

    /** @return list<object> */
    private function observationRows(Caller $caller, string $windowId): array
    {
        $billing = $this->billingDb ?? throw new LogicException('Billing DB not booted.');

        return $billing->transaction(static function () use ($billing, $caller, $windowId): array {
            RlsSessionContext::apply($billing, $caller, ['billium.intent_owner_namespace' => 'saas-billing']);

            return $billing->table('billing.billium_feed_observation_command')->useWritePdo()
                ->where('installation_ref', $caller->installationRef)
                ->whereRaw("payload->>'window_id' = ?", [$windowId])
                ->orderBy('id')
                ->get(['id', 'command_ref', 'binding_digest', 'proof_digest', 'disposition', 'payload'])
                ->all();
        });
    }

    private function completenessCount(Caller $caller, int $evidenceSeq): int
    {
        $billing = $this->billingDb ?? throw new LogicException('Billing DB not booted.');

        return $billing->transaction(static function () use ($billing, $caller, $evidenceSeq): int {
            RlsSessionContext::apply($billing, $caller);

            return $billing->table('billing.billium_usage_source_completeness')->useWritePdo()
                ->where([
                    'seller_ref' => $caller->sellerRef,
                    'environment' => $caller->environment,
                    'source_ref' => self::SOURCE,
                    'evidence_seq' => $evidenceSeq,
                ])
                ->count();
        });
    }

    private function totalCompletenessCount(Caller $caller): int
    {
        $billing = $this->billingDb ?? throw new LogicException('Billing DB not booted.');

        return $billing->transaction(static function () use ($billing, $caller): int {
            RlsSessionContext::apply($billing, $caller);

            return $billing->table('billing.billium_usage_source_completeness')->useWritePdo()
                ->where([
                    'seller_ref' => $caller->sellerRef,
                    'environment' => $caller->environment,
                    'source_ref' => self::SOURCE,
                ])
                ->count();
        });
    }

    private function checkpointCount(Caller $caller, string $windowId): int
    {
        return $this->workerDb()->table('entitlements.cp_billable_feed_checkpoints')
            ->where([
                'installation_ref' => $caller->installationRef,
                'seller_ref' => $caller->sellerRef,
                'environment' => $caller->environment,
                'source_ref' => self::SOURCE,
                'space_id' => self::SPACE_UUID,
                'window_id' => $windowId,
            ])
            ->count();
    }

    private function checkpointRow(Caller $caller, string $windowId, int $generation): ?object
    {
        return $this->workerDb()->table('entitlements.cp_billable_feed_checkpoints')
            ->where([
                'installation_ref' => $caller->installationRef,
                'seller_ref' => $caller->sellerRef,
                'environment' => $caller->environment,
                'source_ref' => self::SOURCE,
                'space_id' => self::SPACE_UUID,
                'window_id' => $windowId,
                'generation' => $generation,
            ])
            ->first(['watermark', 'observation_id']);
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
