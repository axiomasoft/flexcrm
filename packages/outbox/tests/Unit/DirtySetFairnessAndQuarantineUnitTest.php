<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Unit;

use Illuminate\Database\ConnectionInterface;
use FlexChassis\Outbox\DirtySet\ActiveAccountTarget;
use FlexChassis\Outbox\DirtySet\FaultIsolatedWorkerLoop;
use FlexChassis\Outbox\DirtySet\ReconciliationSweeper;
use FlexChassis\Outbox\DirtySet\RedisDirtySetCoordinator;
use FlexChassis\Outbox\DirtySet\RuntimePoisonedException;
use FlexChassis\Outbox\DirtySet\TenantQuarantinePolicy;
use FlexChassis\Outbox\DirtySet\TenantSliceResult;
use FlexChassis\Outbox\Tests\Support\InMemoryDirtySetRedis;
use PHPUnit\Framework\TestCase;
use stdClass;

final class DirtySetFairnessAndQuarantineUnitTest extends TestCase
{
    public function test_zadd_nx_never_shifts_scores_and_fair_quantum_prevents_starvation(): void
    {
        $redis = new InMemoryDirtySetRedis();
        $coordinator = new RedisDirtySetCoordinator($redis, shardCount: 1);
        $quarantine = new TenantQuarantinePolicy($redis, shardCount: 1);

        $coordinator->signal('acc_noisy', 1000);
        // Subsequent signals on acc_noisy must NOT overwrite score 1000
        $this->assertFalse($coordinator->signal('acc_noisy', 5000));
        $this->assertSame(1000, $coordinator->dirtyScore('acc_noisy'));

        $coordinator->signal('acc_small', 1010);

        $queues = [
            'acc_noisy' => 150,
            'acc_small' => 5,
        ];
        $deliveredOrder = [];
        $worker = new FaultIsolatedWorkerLoop($coordinator, $quarantine);

        $slices = $worker->runSlices(function (string $accountId, int $maxBatch, int $maxSliceMs) use (&$queues, &$deliveredOrder): TenantSliceResult {
            $this->assertSame(50, $maxBatch);
            $this->assertSame(1500, $maxSliceMs);
            $take = min($maxBatch, $queues[$accountId]);
            $queues[$accountId] -= $take;
            $deliveredOrder[] = $accountId.':'.$take;

            return new TenantSliceResult($take, $queues[$accountId] > 0);
        }, 6, 1100);

        $this->assertSame('acc_noisy:50', $deliveredOrder[0]);
        $this->assertSame('acc_small:5', $deliveredOrder[1], 'acc_small must finish by slice #2.');
        $this->assertSame(0, $queues['acc_small']);
        $this->assertSame(0, $queues['acc_noisy']);
        $this->assertCount(6, $slices);
    }

    public function test_expired_inflight_lease_is_reclaimed_and_poison_quarantines_with_exit_75(): void
    {
        $redis = new InMemoryDirtySetRedis();
        $coordinator = new RedisDirtySetCoordinator($redis, shardCount: 1, inflightTtlMs: 30_000);
        $quarantine = new TenantQuarantinePolicy($redis, shardCount: 1);

        $coordinator->signal('acc_orphan', 1000);
        $claim1 = $coordinator->claimNext(0, 2000);
        $this->assertNotNull($claim1);
        $this->assertSame(32000, $claim1->inflightExpiresAtMs);

        // Before expiry, nothing available
        $this->assertNull($coordinator->claimNext(0, 15000));

        // After 30s expiry, reclaimed and popped cleanly
        $claim2 = $coordinator->claimNext(0, 32001);
        $this->assertNotNull($claim2);
        $this->assertSame('acc_orphan', $claim2->accountId);
        $coordinator->complete('acc_orphan');

        // Poisoned tenant -> quarantine + exit(75)
        $coordinator->signal('acc_bad', 40000);
        $coordinator->signal('acc_good', 40001);

        $capturedExit = null;
        $worker = new FaultIsolatedWorkerLoop(
            coordinator: $coordinator,
            quarantine: $quarantine,
            exitHandler: static function (int $code) use (&$capturedExit): void {
                $capturedExit = $code;
            },
        );

        $step = $worker->runOnce(static function (): TenantSliceResult {
            throw new RuntimePoisonedException('ConnectionHygiene::resetAll failed');
        }, 41000);

        $this->assertTrue($step->quarantined);
        $this->assertSame(75, $step->exitCode);
        $this->assertSame(75, $capturedExit);
        $this->assertTrue($quarantine->isQuarantined('acc_bad', 41000));
        $this->assertNull($coordinator->dirtyScore('acc_bad'));
        $this->assertNull($coordinator->inflightScore('acc_bad'));

        // Healthy account runs immediately in respawned worker
        $goodProcessed = false;
        $step2 = $worker->runOnce(static function (string $accountId) use (&$goodProcessed): TenantSliceResult {
            $goodProcessed = ($accountId === 'acc_good');

            return new TenantSliceResult(1, false);
        }, 41005);

        $this->assertTrue($goodProcessed);
        $this->assertSame('acc_good', $step2->accountId);
    }

    public function test_reconciliation_sweeper_recovers_stale_rows_and_isolates_broken_db(): void
    {
        $redis = new InMemoryDirtySetRedis();
        $coordinator = new RedisDirtySetCoordinator($redis, shardCount: 4);

        $goodDb = $this->createStub(ConnectionInterface::class);
        $goodDb->method('select')->willReturnCallback(static function (string $query): array {
            if (str_contains($query, 'sweep_unpublished_events_v1')) {
                $row = new stdClass();
                $row->event_id = '0194f3a2-0000-7000-8000-000000000301';
                $row->occurred_at_ms = 1_795_975_000_000;

                return [$row];
            }

            return [];
        });

        $brokenDb = $this->createStub(ConnectionInterface::class);
        $brokenDb->method('select')->willThrowException(new \RuntimeException('broken tenant connection'));

        $sweeper = new ReconciliationSweeper(
            signal: $coordinator,
            activeAccountsProvider: static fn (): array => [
                new ActiveAccountTarget('acc_broken', $brokenDb),
                new ActiveAccountTarget('acc_healthy', $goodDb),
            ],
        );

        $report = $sweeper->sweepOnce();

        $this->assertSame(2, $report->scannedAccounts);
        $this->assertSame(1, $report->requeuedAccounts);
        $this->assertSame(1, $report->staleEventsFound);
        $this->assertSame(['acc_healthy'], $report->requeuedAccountIds);
        $this->assertArrayHasKey('acc_broken', $report->failedAccounts);
        $this->assertSame(1_795_975_000_000, $coordinator->dirtyScore('acc_healthy'));
    }
}
