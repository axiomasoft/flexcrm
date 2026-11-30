<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Integration;

use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexChassis\Outbox\DirtySet\FaultIsolatedWorkerLoop;
use FlexChassis\Outbox\DirtySet\RedisDirtySetCoordinator;
use FlexChassis\Outbox\DirtySet\RuntimePoisonedException;
use FlexChassis\Outbox\DirtySet\TenantQuarantinePolicy;
use FlexChassis\Outbox\DirtySet\TenantSliceResult;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Outbox\Tests\Support\OutboxFixture;
use FlexChassis\Outbox\Writer\AfterCommitDirtySetPublisher;
use FlexChassis\Outbox\Writer\OutboxWriter;
use PHPUnit\Framework\TestCase;

/**
 * F08: Fault-isolated tenant worker OS exit(75) + quarantine blast-radius containment.
 */
final class PoisonTenantWorkerIsolationTest extends TestCase
{
    public function test_poisoned_tenant_child_exits_75_is_quarantined_and_healthy_neighbor_delivers_immediately(): void
    {
        $this->assertTrue(function_exists('pcntl_fork'), 'pcntl extension must be enabled for F08 worker exit(75) test.');

        $admin = OutboxPgAndRedisTestSupport::adminPdo();
        $dbBadName = OutboxPgAndRedisTestSupport::createTempDatabase($admin, 'p14_poison_bad_');
        $dbGoodName = OutboxPgAndRedisTestSupport::createTempDatabase($admin, 'p14_poison_good_');
        $keyPrefix = 'p14_f08_'.bin2hex(random_bytes(4));

        $accBad = UuidV7::generate();
        $accGood = UuidV7::generate();

        $dbBad = null;
        $dbGood = null;
        $rawRedis = null;

        try {
            // Setup both tenant DBs and live Redis state, then disconnect before pcntl_fork().
            $dbBad = OutboxPgAndRedisTestSupport::postgresConnection($dbBadName);
            $dbGood = OutboxPgAndRedisTestSupport::postgresConnection($dbGoodName);
            OutboxPgAndRedisTestSupport::installIntegrationSchema($dbBad);
            OutboxPgAndRedisTestSupport::installIntegrationSchema($dbGood);

            $redis = OutboxPgAndRedisTestSupport::redisClient();
            $coordinator = new RedisDirtySetCoordinator($redis, shardCount: 1, keyPrefix: $keyPrefix);

            $pubBad = new AfterCommitDirtySetPublisher(new OutboxWriter(), $coordinator);
            $pubGood = new AfterCommitDirtySetPublisher(new OutboxWriter(), $coordinator);

            $badTime = new \DateTimeImmutable('2026-11-30T10:00:01.000000+00:00', new \DateTimeZone('UTC'));
            $goodTime = new \DateTimeImmutable('2026-11-30T10:00:02.000000+00:00', new \DateTimeZone('UTC'));

            $dbBad->transaction(static function () use ($dbBad, $pubBad, $accBad, $badTime): void {
                $pubBad->publish($dbBad, OutboxFixture::envelope(accountId: $accBad, orderingSeq: 1, occurredAt: $badTime), ['webhook_out']);
            });
            $dbGood->transaction(static function () use ($dbGood, $pubGood, $accGood, $goodTime): void {
                $pubGood->publish($dbGood, OutboxFixture::envelope(accountId: $accGood, orderingSeq: 1, occurredAt: $goodTime), ['webhook_out']);
            });

            $badScore = $coordinator->dirtyScore($accBad);
            $goodScore = $coordinator->dirtyScore($accGood);
            $this->assertNotNull($badScore);
            $this->assertNotNull($goodScore);
            $this->assertLessThan($goodScore, $badScore);

            // Close ALL DB and Redis sockets before pcntl_fork so parent and child never share file descriptors.
            $dbBad->disconnect();
            $dbGood->disconnect();
            $dbBad = null;
            $dbGood = null;
            $admin = null;
            unset($redis, $coordinator, $pubBad, $pubGood, $admin);

            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid, 'pcntl_fork() failed.');

            $faultNowMs = 1_800_000_000_000;
            if ($pid === 0) {
                $childRedis = OutboxPgAndRedisTestSupport::redisClient();
                $childCoordinator = new RedisDirtySetCoordinator($childRedis, shardCount: 1, keyPrefix: $keyPrefix);
                $childQuarantine = new TenantQuarantinePolicy($childRedis, shardCount: 1, keyPrefix: $keyPrefix);
                // No exitHandler override: FaultIsolatedWorkerLoop MUST terminate OS process with exit(75).
                $childLoop = new FaultIsolatedWorkerLoop($childCoordinator, $childQuarantine);

                $childLoop->runOnce(static function (string $accountId): TenantSliceResult {
                    if ($accountId !== '') {
                        throw new RuntimePoisonedException('Simulated fatal poisoned tenant runtime exception');
                    }

                    return new TenantSliceResult(0, false);
                }, $faultNowMs);

                // Unreachable unless exit(75) failed to terminate child process.
                exit(0);
            }

            $status = 0;
            $waited = pcntl_waitpid($pid, $status);
            $this->assertSame($pid, $waited);
            $this->assertTrue(pcntl_wifexited($status), 'Worker child must exit normally via EX_TEMPFAIL.');
            $this->assertSame(75, pcntl_wexitstatus($status), 'Poisoned tenant worker must exit with EX_TEMPFAIL (75).');

            // Reconnect parent admin + Redis and inspect quarantine + respawned worker processing healthy neighbor.
            $admin = OutboxPgAndRedisTestSupport::adminPdo();
            $redisAfter = OutboxPgAndRedisTestSupport::redisClient();
            $coordinatorAfter = new RedisDirtySetCoordinator($redisAfter, shardCount: 1, keyPrefix: $keyPrefix);
            $quarantineAfter = new TenantQuarantinePolicy($redisAfter, shardCount: 1, keyPrefix: $keyPrefix);

            $this->assertTrue($quarantineAfter->isQuarantined($accBad, $faultNowMs + 500));
            $untilMs = $quarantineAfter->quarantineUntilMs($accBad);
            $this->assertNotNull($untilMs);
            $this->assertLessThanOrEqual($faultNowMs + TenantQuarantinePolicy::MAX_QUARANTINE_MS, $untilMs);
            $this->assertNull($coordinatorAfter->inflightScore($accBad));

            // Respawned fresh worker process claims acc_good directly and delivers 100%.
            $dbGood = OutboxPgAndRedisTestSupport::postgresConnection($dbGoodName);
            $consumer = new FencedConsumer();
            $respawnedLoop = new FaultIsolatedWorkerLoop($coordinatorAfter, $quarantineAfter);

            $step = $respawnedLoop->runOnce(static function (string $accountId, int $maxBatch) use (
                $accGood,
                $dbGood,
                $consumer,
            ): TenantSliceResult {
                self::assertSame($accGood, $accountId);
                $handler = new class implements ConsumerHandlerInterface
                {
                    public function consumerName(): string
                    {
                        return 'webhook_out';
                    }

                    public function handle(ConsumedDelivery $delivery): void {}
                };

                $res = $consumer->consumeBatch($dbGood, $handler, 'worker-respawn', $maxBatch);

                return new TenantSliceResult($res->ackedCount, false);
            }, $faultNowMs + 1000);

            $this->assertSame($accGood, $step->accountId);
            $this->assertSame(1, $step->processedCount);
            $ackedGood = (int) $dbGood->selectOne("SELECT count(*) AS cnt FROM integration.deliveries WHERE state = 'acked'")->cnt;
            $this->assertSame(1, $ackedGood);
        } finally {
            $rawRedis = OutboxPgAndRedisTestSupport::connectRawRedis();
            $rawRedis->del(
                $keyPrefix.':dirty:0',
                $keyPrefix.':inflight:0',
                $keyPrefix.':quarantine:0',
            );
            $dbBad?->disconnect();
            $dbGood?->disconnect();
            $dbBad = null;
            $dbGood = null;
            $admin ??= OutboxPgAndRedisTestSupport::adminPdo();
            OutboxPgAndRedisTestSupport::dropTempDatabase($admin, $dbBadName);
            OutboxPgAndRedisTestSupport::dropTempDatabase($admin, $dbGoodName);
        }
    }
}
