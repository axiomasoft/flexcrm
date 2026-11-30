<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Tests\Support\FakePgConnection;
use FlexChassis\Outbox\Contracts\DirtySetSignalInterface;
use FlexChassis\Outbox\Tests\Support\InMemoryDirtySetRedis;
use FlexChassis\Outbox\Tests\Support\OutboxFixture;
use FlexChassis\Outbox\Writer\AfterCommitDirtySetPublisher;
use FlexChassis\Outbox\Writer\NullTransportPublisher;
use FlexChassis\Outbox\Writer\OutboxEnvelopeMismatchException;
use FlexChassis\Outbox\Writer\OutboxIoInTransactionException;
use FlexChassis\Outbox\Writer\OutboxTransactionRequiredException;
use FlexChassis\Outbox\Writer\OutboxWriter;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class OutboxWriterAndAfterCommitTest extends TestCase
{
    public function test_writer_refuses_calls_outside_transaction(): void
    {
        $db = new FakePgConnection();
        $writer = new OutboxWriter();

        $this->expectException(OutboxTransactionRequiredException::class);
        $writer->write($db, OutboxFixture::envelope());
    }

    public function test_writer_rejects_mismatched_payload_jcs_digest(): void
    {
        $db = new FakePgConnection();
        $writer = new OutboxWriter();

        $badEnvelope = new EventEnvelope(
            eventId: '0194f3a2-0000-7000-8000-000000000301',
            eventType: 'crm.deal.stage_changed',
            schemaVersion: 1,
            occurredAt: new DateTimeImmutable('2026-11-30T10:00:00+00:00'),
            producerCell: 'crm',
            routingScope: 'intra_account',
            accountId: OutboxFixture::ACCOUNT_A,
            scopeId: OutboxFixture::COMPANY_A,
            originScopeType: 'company',
            originScopeId: OutboxFixture::COMPANY_A,
            actorType: 'human',
            actorId: OutboxFixture::ACTOR_A,
            activeRoleId: OutboxFixture::ROLE_A,
            orderingKey: 'deal:1',
            orderingSeq: 1,
            revision: 1,
            payloadSha256: 'jcs-sha256-v1:'.str_repeat('0', 64),
            traceparent: OutboxFixture::TRACEPARENT,
            causationId: null,
            correlationId: null,
            payload: ['amount' => '100'],
        );

        $db->beginTransaction();
        try {
            $this->expectException(OutboxEnvelopeMismatchException::class);
            $writer->write($db, $badEnvelope);
        } finally {
            $db->rollBack();
        }
    }

    public function test_after_commit_publisher_fires_signal_strictly_outside_tx_with_50ms_budget_and_ignores_redis_outage(): void
    {
        $observedTxLevels = [];
        $observedBudgets = [];
        $redis = new InMemoryDirtySetRedis();

        $signal = new class($observedTxLevels, $observedBudgets, $redis) implements DirtySetSignalInterface
        {
            /**
             * @param  list<int>  $levels
             * @param  list<int>  $budgets
             */
            public function __construct(
                private array &$levels,
                private array &$budgets,
                private InMemoryDirtySetRedis $redis,
            ) {}

            public ?Connection $conn = null;

            public function signal(string $accountId, int $occurredAtMs, int $budgetMs = 50): bool
            {
                $this->levels[] = $this->conn?->transactionLevel() ?? -1;
                $this->budgets[] = $budgetMs;

                return $this->redis->zAddNx('outbox:dirty:{0}', $occurredAtMs, $accountId, $budgetMs);
            }
        };

        $conn = $this->makeSqliteConnectionWithPublishStub();
        $conn->setTransactionManager(new DatabaseTransactionsManager());
        $signal->conn = $conn;

        $publisher = new AfterCommitDirtySetPublisher(new OutboxWriter(), $signal);

        $conn->transaction(function () use ($publisher, $conn, &$observedTxLevels): void {
            $publisher->publish($conn, OutboxFixture::envelope(), ['crm_projector']);
            $this->assertSame([], $observedTxLevels, 'Redis ZADD NX must NOT run before commit.');
        });

        $this->assertSame([0], $observedTxLevels, 'Redis ZADD NX must run at transactionLevel === 0.');
        $this->assertSame([50], $observedBudgets);
        $this->assertSame(1, $redis->zCard('outbox:dirty:{0}'));

        // Simulate rollback -> 0 signals emitted
        $observedTxLevels = [];
        try {
            $conn->transaction(function () use ($publisher, $conn): void {
                $publisher->publish($conn, OutboxFixture::envelope());
                throw new RuntimeException('rollback me');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame([], $observedTxLevels);

        // Simulate Redis outage -> must NOT throw into HTTP response
        $redis->failOnZAddNx = true;
        $capturedError = null;
        $resilientPublisher = new AfterCommitDirtySetPublisher(
            new OutboxWriter(),
            $signal,
            50,
            static function (\Throwable $e) use (&$capturedError): void {
                $capturedError = $e;
            },
        );
        $receipt = $resilientPublisher->publish($conn, OutboxFixture::envelope());
        $this->assertFalse($receipt->signaled);
        $this->assertInstanceOf(RuntimeException::class, $capturedError);
    }

    public function test_flush_deferred_signals_refuses_open_transaction(): void
    {
        $conn = $this->makeSqliteConnectionWithPublishStub();
        $redis = new InMemoryDirtySetRedis();
        $signal = new class($redis) implements DirtySetSignalInterface
        {
            public function __construct(private InMemoryDirtySetRedis $redis) {}

            public function signal(string $accountId, int $occurredAtMs, int $budgetMs = 50): bool
            {
                return $this->redis->zAddNx('outbox:dirty:{0}', $occurredAtMs, $accountId, $budgetMs);
            }
        };

        $publisher = new AfterCommitDirtySetPublisher(new OutboxWriter(), $signal);
        $conn->beginTransaction();
        $publisher->publish($conn, OutboxFixture::envelope());
        $this->assertCount(1, $publisher->pendingSignalsFor($conn));

        try {
            $this->expectException(OutboxIoInTransactionException::class);
            $publisher->flushDeferredSignals($conn);
        } finally {
            $conn->rollBack();
            $publisher->discardDeferredSignals($conn);
        }
    }

    public function test_null_transport_publisher_writes_without_signaling(): void
    {
        $conn = $this->makeSqliteConnectionWithPublishStub();
        $publisher = new NullTransportPublisher(new OutboxWriter());
        $receipt = $publisher->publish($conn, OutboxFixture::envelope());

        $this->assertFalse($receipt->signaled);
        $this->assertNotSame('', $receipt->createdAtRaw);
    }

    private function makeSqliteConnectionWithPublishStub(): Connection
    {
        $pdo = new PDO('sqlite::memory:');

        return new class($pdo, config: ['name' => 'outbox-test']) extends Connection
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
    }
}
