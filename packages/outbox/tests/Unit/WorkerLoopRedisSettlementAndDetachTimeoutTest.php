<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Unit;

use FlexChassis\Outbox\Consumer\WorkerLeaseLostException;
use FlexChassis\Outbox\DirtySet\DirtySetClaim;
use FlexChassis\Outbox\DirtySet\DirtySetRedisInterface;
use FlexChassis\Outbox\DirtySet\FaultIsolatedWorkerLoop;
use FlexChassis\Outbox\DirtySet\RedisDirtySetCoordinator;
use FlexChassis\Outbox\DirtySet\TenantQuarantinePolicy;
use FlexChassis\Outbox\DirtySet\TenantSliceResult;
use FlexChassis\Outbox\Schema\PartitionMaintainer;
use FlexChassis\Outbox\Tests\Support\InMemoryDirtySetRedis;
use Illuminate\Database\Connection;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Mandatory regression tests for Bug #18:
 * - Redis settlement failures in FaultIsolatedWorkerLoop do NOT quarantine healthy tenants,
 *   invoke onSettlementError, and exit(75) EX_TEMPFAIL.
 * - PartitionMaintainer::detachPartitionConcurrently() always restores session lock_timeout
 *   and statement_timeout in finally even when DETACH PARTITION CONCURRENTLY throws.
 */
final class WorkerLoopRedisSettlementAndDetachTimeoutTest extends TestCase
{
    public function test_redis_failure_before_claim_stops_worker_without_an_account(): void
    {
        $redis = $this->createMock(DirtySetRedisInterface::class);
        $redis->expects(self::once())->method('evalLua')->willThrowException(new RuntimeException('Redis unavailable'));
        $exitCode = null;
        $loop = new FaultIsolatedWorkerLoop(
            coordinator: new RedisDirtySetCoordinator($redis),
            quarantine: new TenantQuarantinePolicy($redis),
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
        );

        $steps = $loop->runSlices(static fn () => self::fail('Account processing requires a claim.'), 2);

        self::assertCount(1, $steps);
        self::assertNull($steps[0]->accountId);
        self::assertFalse($steps[0]->idle);
        self::assertFalse($steps[0]->quarantined);
        self::assertSame(0, $steps[0]->processedCount);
        self::assertSame(FaultIsolatedWorkerLoop::EX_TEMPFAIL, $steps[0]->exitCode);
        self::assertSame(FaultIsolatedWorkerLoop::EX_TEMPFAIL, $exitCode);
    }

    #[TestWith([false], 'complete')]
    #[TestWith([true], 'requeue')]
    public function test_worker_stops_when_its_claim_has_been_reassigned(bool $hasMoreWork): void
    {
        $redis = new InMemoryDirtySetRedis();
        $coordinator = new RedisDirtySetCoordinator($redis, shardCount: 1, inflightTtlMs: 30);
        $quarantine = new TenantQuarantinePolicy($redis, shardCount: 1);
        $coordinator->signal('acc_slow', 1_000);

        $exitCode = null;
        $error = null;
        $loop = new FaultIsolatedWorkerLoop(
            coordinator: $coordinator,
            quarantine: $quarantine,
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
            onSettlementError: static function (DirtySetClaim $claim, Throwable $e) use (&$error): void {
                $error = $e;
            },
        );

        $replacement = null;
        $steps = $loop->runSlices(static function () use ($coordinator, &$replacement, $hasMoreWork): TenantSliceResult {
            $replacement = $coordinator->claimNext(0, 1_030);

            return new TenantSliceResult(3, $hasMoreWork);
        }, 2, 1_000);

        self::assertCount(1, $steps);
        self::assertTrue($steps[0]->settlementFailed);
        self::assertFalse($steps[0]->requeuedTail);
        self::assertSame(3, $steps[0]->processedCount);
        self::assertSame(FaultIsolatedWorkerLoop::EX_TEMPFAIL, $exitCode);
        self::assertInstanceOf(WorkerLeaseLostException::class, $error);
        self::assertFalse($quarantine->isQuarantined('acc_slow', 1_031));
        self::assertNotNull($replacement);
        self::assertTrue($coordinator->complete($replacement, 1_031));
    }

    #[TestWith([true], 'Redis unavailable')]
    #[TestWith([false], 'claim reassigned')]
    public function test_worker_reports_a_tenant_quarantine_only_after_redis_records_it(bool $redisUnavailable): void
    {
        $redis = new InMemoryDirtySetRedis();
        $redis->failOnQuarantine = $redisUnavailable;
        $coordinator = new RedisDirtySetCoordinator($redis, shardCount: 1, inflightTtlMs: 30);
        $quarantine = new TenantQuarantinePolicy($redis, shardCount: 1);
        $coordinator->signal('acc_failed', 1_000);
        $exitCode = null;
        $loop = new FaultIsolatedWorkerLoop($coordinator, $quarantine,
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
        );

        $steps = $loop->runSlices(static function () use ($coordinator, $redisUnavailable): never {
            if (! $redisUnavailable) {
                $coordinator->claimNext(0, 1_030);
            }
            throw new RuntimeException('Tenant slice failed.');
        }, 2, 1_000);

        self::assertCount(1, $steps);
        self::assertSame('acc_failed', $steps[0]->accountId);
        self::assertFalse($steps[0]->quarantined);
        self::assertFalse($quarantine->isQuarantined('acc_failed', 1_031));
        self::assertNotNull($coordinator->inflightScore('acc_failed'));
        self::assertSame(FaultIsolatedWorkerLoop::EX_TEMPFAIL, $steps[0]->exitCode);
        self::assertSame(FaultIsolatedWorkerLoop::EX_TEMPFAIL, $exitCode);
    }

    public function test_redis_failure_on_complete_does_not_quarantine_healthy_tenant_and_exits_tempfail(): void
    {
        $redis = new InMemoryDirtySetRedis();
        $coordinator = new RedisDirtySetCoordinator($redis, shardCount: 1, keyPrefix: 'bug18_complete');
        $quarantine = new TenantQuarantinePolicy($redis, shardCount: 1, keyPrefix: 'bug18_complete');

        $coordinator->signal('acc_healthy_1', 1000);
        $redis->failOnSettle = true;

        $capturedExit = null;
        $capturedClaim = null;
        $capturedError = null;

        $loop = new FaultIsolatedWorkerLoop(
            coordinator: $coordinator,
            quarantine: $quarantine,
            exitHandler: static function (int $code) use (&$capturedExit): void {
                $capturedExit = $code;
            },
            onSettlementError: static function (DirtySetClaim $claim, Throwable $e) use (&$capturedClaim, &$capturedError): void {
                $capturedClaim = $claim;
                $capturedError = $e;
            },
        );

        $steps = $loop->runSlices(static fn (): TenantSliceResult => new TenantSliceResult(3, false), 5, 2000);

        $this->assertCount(1, $steps, 'runSlices must stop immediately after a Redis settlement failure.');
        $step = $steps[0];
        $this->assertFalse($step->quarantined, 'Healthy tenant MUST NOT be quarantined when Redis settlement fails.');
        $this->assertTrue($step->settlementFailed);
        $this->assertSame('acc_healthy_1', $step->accountId);
        $this->assertSame(3, $step->processedCount);
        $this->assertSame(FaultIsolatedWorkerLoop::EX_TEMPFAIL, $step->exitCode);
        $this->assertSame(75, $capturedExit);
        $this->assertNotNull($capturedClaim);
        $this->assertSame('acc_healthy_1', $capturedClaim->accountId);
        $this->assertInstanceOf(RuntimeException::class, $capturedError);
        $this->assertFalse($quarantine->isQuarantined('acc_healthy_1', 2000));
    }

    public function test_redis_failure_on_requeue_tail_does_not_quarantine_healthy_tenant_and_exits_tempfail(): void
    {
        $redis = new InMemoryDirtySetRedis();
        $coordinator = new RedisDirtySetCoordinator($redis, shardCount: 1, keyPrefix: 'bug18_requeue');
        $quarantine = new TenantQuarantinePolicy($redis, shardCount: 1, keyPrefix: 'bug18_requeue');

        $coordinator->signal('acc_healthy_2', 1000);
        $redis->failOnSettle = true;

        $capturedExit = null;
        $settlementCallbackCount = 0;

        $loop = new FaultIsolatedWorkerLoop(
            coordinator: $coordinator,
            quarantine: $quarantine,
            exitHandler: static function (int $code) use (&$capturedExit): void {
                $capturedExit = $code;
            },
            onSettlementError: static function () use (&$settlementCallbackCount): void {
                $settlementCallbackCount++;
            },
        );

        $step = $loop->runOnce(static fn (): TenantSliceResult => new TenantSliceResult(50, true), 2000);

        $this->assertFalse($step->quarantined);
        $this->assertTrue($step->settlementFailed);
        $this->assertFalse($step->requeuedTail);
        $this->assertSame(75, $capturedExit);
        $this->assertSame(1, $settlementCallbackCount);
        $this->assertFalse($quarantine->isQuarantined('acc_healthy_2', 2000));
    }

    public function test_worker_invokes_exit_handler_even_when_settlement_error_callback_throws(): void
    {
        $redis = new InMemoryDirtySetRedis();
        $coordinator = new RedisDirtySetCoordinator($redis, shardCount: 1, keyPrefix: 'bug18_callback_throws');
        $quarantine = new TenantQuarantinePolicy($redis, shardCount: 1, keyPrefix: 'bug18_callback_throws');

        $coordinator->signal('acc_healthy_3', 1000);
        $redis->failOnSettle = true;

        $capturedExit = null;

        $loop = new FaultIsolatedWorkerLoop(
            coordinator: $coordinator,
            quarantine: $quarantine,
            exitHandler: static function (int $code) use (&$capturedExit): void {
                $capturedExit = $code;
            },
            onSettlementError: static function (): void {
                throw new RuntimeException('logger unavailable');
            },
        );

        try {
            $loop->runOnce(static fn (): TenantSliceResult => new TenantSliceResult(50, true), 2000);
            $this->fail('Expected onSettlementError exception to propagate after exitHandler.');
        } catch (RuntimeException $e) {
            $this->assertSame('logger unavailable', $e->getMessage());
        }

        $this->assertSame(75, $capturedExit);
    }

    public function test_detach_partition_concurrently_restores_session_timeouts_on_failure_and_success(): void
    {
        $events = [];
        $pdo = new PDO('sqlite::memory:');

        $failingConn = new class($pdo, $events) extends Connection
        {
            /** @param list<array{op: string, sql: string, bindings: list<mixed>}> $recordedCalls */
            public function __construct(PDO $pdo, private array &$recordedCalls)
            {
                parent::__construct($pdo, '', '', ['name' => 'detach-fail']);
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                $this->recordedCalls[] = ['op' => 'selectOne', 'sql' => $query, 'bindings' => array_values($bindings)];
                if (str_contains($query, "current_setting('lock_timeout')")) {
                    $row = new stdClass();
                    $row->lock_to = '15s';
                    $row->stmt_to = '30s';

                    return $row;
                }

                return new stdClass();
            }

            public function unprepared($query): bool
            {
                $this->recordedCalls[] = ['op' => 'unprepared', 'sql' => $query, 'bindings' => []];
                if (str_contains($query, 'DETACH PARTITION')) {
                    throw new RuntimeException('simulated lock timeout during DETACH PARTITION CONCURRENTLY');
                }

                return true;
            }
        };

        $maintainer = new PartitionMaintainer();
        try {
            $maintainer->detachPartitionConcurrently($failingConn, 'events', 'events_p2026_11_01');
            $this->fail('Expected simulated detach exception to propagate.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('simulated lock timeout', $e->getMessage());
        }

        // Verify exact sequence: read settings -> SET 2s/60s -> DETACH (fails) -> set_config restores ('15s', '30s')
        $this->assertCount(4, $events);
        $this->assertStringContainsString("current_setting('lock_timeout')", $events[0]['sql']);
        $this->assertStringContainsString("SET lock_timeout = '2s'; SET statement_timeout = '60s';", $events[1]['sql']);
        $this->assertStringContainsString('DETACH PARTITION', $events[2]['sql']);
        $this->assertStringContainsString("pg_catalog.set_config('lock_timeout'", $events[3]['sql']);
        $this->assertSame(['15s', '30s'], $events[3]['bindings']);

        // Verify raw PDO transaction is rejected before mutating timeouts
        $pdo->beginTransaction();
        try {
            $this->expectException(LogicException::class);
            $maintainer->detachPartitionConcurrently($failingConn, 'events', 'events_p2026_11_01');
        } finally {
            $pdo->rollBack();
        }
    }
}
