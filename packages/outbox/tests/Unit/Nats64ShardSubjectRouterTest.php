<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Unit;

use FlexChassis\Kernel\Tests\Support\FakePgConnection;
use FlexChassis\Outbox\Consumer\ConsumerDiagnostics;
use FlexChassis\Outbox\Tests\Support\InMemoryDirtySetRedis;
use FlexChassis\Outbox\Tests\Support\OutboxFixture;
use FlexChassis\Outbox\Transport\Nats64ShardSubjectRouter;
use FlexChassis\Outbox\Transport\NatsJetStreamTriggerSeam;
use FlexChassis\Outbox\Transport\NatsPublishBridgeInterface;
use FlexChassis\Outbox\Transport\NatsRoutedMessage;
use FlexChassis\Outbox\Writer\AfterCommitDirtySetPublisher;
use FlexChassis\Outbox\Writer\OutboxWriter;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use stdClass;

final class Nats64ShardSubjectRouterTest extends TestCase
{
    public function test_deterministic_64_shard_routing_and_consumer_filter_cap(): void
    {
        $router = new Nats64ShardSubjectRouter('EVT', 'outbox.v1', 'crc32');
        $shard1 = $router->shardFor(OutboxFixture::ACCOUNT_A);
        $shard2 = $router->shardFor(strtoupper(OutboxFixture::ACCOUNT_A));

        $this->assertSame($shard1, $shard2);
        $this->assertGreaterThanOrEqual(0, $shard1);
        $this->assertLessThan(64, $shard1);
        $this->assertSame(sprintf('EVT_S%02d', $shard1), $router->streamName($shard1));

        $env = OutboxFixture::envelope();
        $routed = $router->route($env, 1_795_975_200_123);
        $this->assertSame($shard1, $routed->shard);
        $this->assertSame($env->eventId, $routed->msgId);
        $this->assertStringContainsString(sprintf('.s%02d.', $shard1), $routed->subject);

        // 64 shards * 4 patterns = 256 < 300 passes
        $okFilters = $router->consumerFilterSubjects(range(0, 63), ['crm.*', 'tsk.*', 'soc.*', 'ntf.*']);
        $this->assertCount(256, $okFilters);

        // 64 shards * 5 patterns = 320 >= 300 throws
        $this->expectException(InvalidArgumentException::class);
        $router->consumerFilterSubjects(range(0, 63), ['a.*', 'b.*', 'c.*', 'd.*', 'e.*']);
    }

    public function test_nats_trigger_seam_activates_only_above_threshold_and_preserves_after_commit_guard(): void
    {
        $redis = new InMemoryDirtySetRedis();
        $signal = new class($redis) implements \FlexChassis\Outbox\Contracts\DirtySetSignalInterface
        {
            public function __construct(private InMemoryDirtySetRedis $redis) {}

            public function signal(string $accountId, int $occurredAtMs, int $budgetMs = 50): bool
            {
                return $this->redis->zAddNx('outbox:dirty:{0}', $occurredAtMs, $accountId, $budgetMs);
            }
        };

        $writer = new OutboxWriter();
        $primaryPub = new AfterCommitDirtySetPublisher($writer, $signal);
        $router = new Nats64ShardSubjectRouter();

        $published = [];
        $conn = new class(new PDO('sqlite::memory:'), config: ['name' => 'outbox-test']) extends Connection
        {
            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                if (str_contains($query, 'publish_event_v1')) {
                    $row = new stdClass();
                    $row->created_at = '2026-11-30 10:00:00.123456+00';

                    return $row;
                }

                return null;
            }
        };
        $conn->setTransactionManager(new DatabaseTransactionsManager());

        $bridge = new class($published, $conn) implements NatsPublishBridgeInterface
        {
            /** @param list<array{tx: int, msg: NatsRoutedMessage}> $published */
            public function __construct(private array &$published, private Connection $conn) {}

            public function publish(NatsRoutedMessage $message, int $budgetMs = 50): bool
            {
                $this->published[] = ['tx' => $this->conn->transactionLevel(), 'msg' => $message];

                return true;
            }
        };

        $seam = new NatsJetStreamTriggerSeam($primaryPub, $signal, $writer, $router, $bridge, epsThreshold: 200);

        $this->assertFalse($seam->shouldActivate(new ConsumerDiagnostics(true, oldestPendingAgeMs: 500), 120));
        $this->assertTrue($seam->shouldActivate(new ConsumerDiagnostics(true, oldestPendingAgeMs: 500), 250));
        $this->assertTrue($seam->shouldActivate(new ConsumerDiagnostics(true, oldestPendingAgeMs: 1200), 50));

        // Inactive: routes to Redis Dirty-Set
        $env = OutboxFixture::envelope();
        $seam->publish($conn, $env);
        $this->assertCount(0, $published);
        $this->assertSame(1, $redis->zCard('outbox:dirty:{0}'));

        // Active: routes to NATS strictly outside TX
        $seam->activateForAccount($env->accountId);
        $conn->transaction(function () use ($seam, $conn, &$published): void {
            $seam->publish($conn, OutboxFixture::envelope());
            $this->assertCount(0, $published, 'NATS publish must NOT run inside TX.');
        });

        $this->assertCount(1, $published);
        $this->assertSame(0, $published[0]['tx']);
    }
}
