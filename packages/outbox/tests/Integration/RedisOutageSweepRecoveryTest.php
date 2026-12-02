<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexChassis\Outbox\Consumer\WorkerLeaseManager;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexChassis\Outbox\DirtySet\ActiveAccountTarget;
use FlexChassis\Outbox\DirtySet\FaultIsolatedWorkerLoop;
use FlexChassis\Outbox\DirtySet\ReconciliationSweeper;
use FlexChassis\Outbox\DirtySet\RedisDirtySetCoordinator;
use FlexChassis\Outbox\DirtySet\TenantQuarantinePolicy;
use FlexChassis\Outbox\DirtySet\TenantSliceResult;
use FlexChassis\Outbox\Tests\Support\OutboxFixture;
use FlexChassis\Outbox\Writer\AfterCommitDirtySetPublisher;
use FlexChassis\Outbox\Writer\OutboxWriter;
use PHPUnit\Framework\TestCase;

/**
 * F07: Redis outage / flush recovery via ReconciliationSweeper + FencedConsumer.
 */
final class RedisOutageSweepRecoveryTest extends TestCase
{
    public function test_redis_flush_outage_is_100_percent_recovered_by_reconciliation_sweeper(): void
    {
        $admin = OutboxPgAndRedisTestSupport::adminPdo();
        $dbName = OutboxPgAndRedisTestSupport::createTempDatabase($admin, 'p14_sweep_');
        $rawRedis = OutboxPgAndRedisTestSupport::connectRawRedis();
        $redis = OutboxPgAndRedisTestSupport::redisClient();
        $keyPrefix = 'p14_f07_'.bin2hex(random_bytes(4));

        $accountId = UuidV7::generate();
        $db = null;

        try {
            $db = OutboxPgAndRedisTestSupport::postgresConnection($dbName);
            OutboxPgAndRedisTestSupport::installIntegrationSchema($db);

            $coordinator = new RedisDirtySetCoordinator($redis, shardCount: 4, keyPrefix: $keyPrefix);
            $publisher = new AfterCommitDirtySetPublisher(new OutboxWriter(), $coordinator);

            // Write 3 events inside a single transaction; verify Redis receives zero signals prior to commit.
            $db->beginTransaction();
            try {
                for ($seq = 1; $seq <= 3; $seq++) {
                    $env = OutboxFixture::envelope(
                        accountId: $accountId,
                        orderingKey: 'deal:recovery',
                        orderingSeq: $seq,
                        payload: ['step' => $seq],
                    );
                    $publisher->publish($db, $env, ['audit_sink']);
                }
                $this->assertNull($coordinator->dirtyScore($accountId), 'Zero Redis IO must occur before DB commit.');
                $db->commit();
            } catch (\Throwable $e) {
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                throw $e;
            }

            $this->assertNotNull($coordinator->dirtyScore($accountId));

            // Simulate loss of this test’s Redis hints while PG events remain unpublished.
            OutboxPgAndRedisTestSupport::deleteDirtySetKeys($rawRedis, $keyPrefix, 4);
            $this->assertNull($coordinator->dirtyScore($accountId));

            // Fresh (<30s) rows must not trigger premature sweeper churn.
            $sweeper = new ReconciliationSweeper(
                signal: $coordinator,
                activeAccountsProvider: static fn (): array => [new ActiveAccountTarget($accountId, $db)],
                staleAfterSeconds: 30,
                limitPerAccount: 100,
            );
            $leaseManager = new WorkerLeaseManager();

            $tooFreshReport = $sweeper->sweepOnce($db, $leaseManager, 'outbox:sweeper:f07', 'sweeper-1', 60);
            $this->assertSame(1, $tooFreshReport->scannedAccounts);
            $this->assertSame(0, $tooFreshReport->requeuedAccounts);
            $this->assertNull($coordinator->dirtyScore($accountId));

            // Age outbox events past 30s stale threshold (synchronizing event_created_at for partition-keyed ACK update).
            $db->unprepared(
                "UPDATE integration.events SET created_at = created_at - interval '45 seconds';"
                ."UPDATE integration.deliveries SET event_created_at = event_created_at - interval '45 seconds';"
            );

            $recoveredReport = $sweeper->sweepOnce($db, $leaseManager, 'outbox:sweeper:f07', 'sweeper-1', 60);
            $this->assertSame(1, $recoveredReport->scannedAccounts);
            $this->assertSame(1, $recoveredReport->requeuedAccounts);
            $this->assertSame(3, $recoveredReport->staleEventsFound);
            $this->assertSame([$accountId], $recoveredReport->requeuedAccountIds);
            $this->assertNotNull($coordinator->dirtyScore($accountId));

            // Worker loop drains all 3 recovered events cleanly and marks events published.
            $quarantine = new TenantQuarantinePolicy($redis, shardCount: 4, keyPrefix: $keyPrefix);
            $loop = new FaultIsolatedWorkerLoop($coordinator, $quarantine);
            $consumer = new FencedConsumer(enforceOrdering: true);

            $handledSeqs = [];
            $step = $loop->runOnce(static function (string $claimedAccount, int $maxBatch, int $deadlineNs) use (
                $accountId,
                $db,
                $consumer,
                &$handledSeqs,
            ): TenantSliceResult {
                self::assertSame($accountId, $claimedAccount);
                $handler = new class($handledSeqs) implements ConsumerHandlerInterface
                {
                    /** @param list<int> $seqs */
                    public function __construct(private array &$seqs) {}

                    public function consumerName(): string
                    {
                        return 'audit_sink';
                    }

                    public function handle(ConsumedDelivery $delivery): void
                    {
                        $this->seqs[] = $delivery->envelope->orderingSeq;
                    }
                };

                $batch = $consumer->consumeBatch($db, $handler, 'worker-f07', $maxBatch, deadlineNs: $deadlineNs);

                return new TenantSliceResult($batch->ackedCount, $batch->deadlineReached);
            });

            $this->assertSame([1, 2, 3], $handledSeqs);
            $this->assertSame(3, $step->processedCount);
            $this->assertFalse($step->requeuedTail);
            $this->assertNull($coordinator->dirtyScore($accountId));

            $unpublishedRemaining = (int) $db->selectOne(
                'SELECT count(*) AS cnt FROM integration.events WHERE published_at IS NULL'
            )->cnt;
            $this->assertSame(0, $unpublishedRemaining);
        } finally {
            OutboxPgAndRedisTestSupport::deleteDirtySetKeys($rawRedis, $keyPrefix, 4);
            $db?->disconnect();
            $db = null;
            OutboxPgAndRedisTestSupport::dropTempDatabase($admin, $dbName);
        }
    }
}
