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

        $slices = $worker->runSlices(function (string $accountId, int $maxBatch, int $deadlineNs) use (&$queues, &$deliveredOrder): TenantSliceResult {
            $this->assertSame(50, $maxBatch);
            $this->assertGreaterThan(hrtime(true), $deadlineNs);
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

        // A fresh signal survives while the existing lease blocks a new claim.
        $this->assertTrue($coordinator->signal('acc_orphan', 3000));
        $this->assertNull($coordinator->claimNext(0, 15000));
        $this->assertSame(3000, $coordinator->dirtyScore('acc_orphan'));

        // After 30s expiry, reclaimed and popped cleanly
        $claim2 = $coordinator->claimNext(0, 32001);
        $this->assertNotNull($claim2);
        $this->assertSame('acc_orphan', $claim2->accountId);
        $this->assertSame(3000, $claim2->dirtyScoreMs);
        $this->assertFalse($coordinator->complete($claim1, 32002));
        $this->assertNull($coordinator->requeueTail($claim1, nowMs: 32002));
        $this->assertNull($quarantine->quarantine($claim1, 32002));
        $this->assertSame($claim2->inflightExpiresAtMs, $coordinator->inflightScore('acc_orphan'));
        $coordinator->signal('acc_orphan', 32003);
        $this->assertTrue($coordinator->complete($claim2, 32003));
        $this->assertSame(32003, $coordinator->dirtyScore('acc_orphan'));
        $claim3 = $coordinator->claimNext(0, 32004);
        $this->assertNotNull($claim3);
        $this->assertTrue($coordinator->complete($claim3, 32004));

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

    public function test_worker_exits_with_tempfail_when_redis_cannot_quarantine(): void
    {
        $redis = new InMemoryDirtySetRedis();
        $redis->failOnQuarantine = true;
        $coordinator = new RedisDirtySetCoordinator($redis, shardCount: 1);
        $quarantine = new TenantQuarantinePolicy($redis, shardCount: 1);
        $exitCode = null;
        $worker = new FaultIsolatedWorkerLoop(
            coordinator: $coordinator,
            quarantine: $quarantine,
            exitHandler: static function (int $code) use (&$exitCode): void {
                $exitCode = $code;
            },
        );

        $coordinator->signal('acc_bad', 1000);
        $worker->runOnce(static function (): TenantSliceResult {
            throw new RuntimePoisonedException('Failed to reset connection.');
        }, 1100);

        $this->assertSame(75, $exitCode);
        $this->assertNotNull($coordinator->inflightScore('acc_bad'));
    }

    public function test_reconciliation_sweeper_recovers_stale_rows_and_isolates_broken_db(): void
    {
        $redis = new InMemoryDirtySetRedis();
        $coordinator = new RedisDirtySetCoordinator($redis, shardCount: 4);

        $goodDb = $this->createStub(ConnectionInterface::class);
        $goodDb->method('transactionLevel')->willReturn(0);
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
        $brokenDb->method('transactionLevel')->willReturn(0);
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

    public function test_claim_next_does_not_starve_beyond_64_inflight_accounts(): void
    {
        $redis = new InMemoryDirtySetRedis();
        $coordinator = new RedisDirtySetCoordinator($redis, shardCount: 1, inflightTtlMs: 30_000);

        for ($i = 0; $i < 70; $i++) {
            $id = sprintf('acc_busy_%03d', $i);
            $coordinator->signal($id, 1000 + $i);
            $claim = $coordinator->claimNext(0, 2000);
            $this->assertNotNull($claim);
            // Re-signal while inflight so all 70 sit at the head of dirty:0
            $coordinator->signal($id, 1500 + $i);
        }
        $coordinator->signal('acc_ready_71', 5000);

        $ready = $coordinator->claimNext(0, 2500);
        $this->assertNotNull($ready);
        $this->assertSame('acc_ready_71', $ready->accountId);
    }

    public function test_claim_next_advances_cursor_by_visited_entries_and_stops_after_one_wrap(): void
    {
        $redis = new InMemoryDirtySetRedis();
        $coordinator = new RedisDirtySetCoordinator($redis, shardCount: 1, keyPrefix: 'cursor_wrap', inflightTtlMs: 30_000);
        $keys = $coordinator->keySchema();
        $nowMs = 1_800_000_000_000;

        // 80 entries: first 2 ready, next 78 blocked (inflight)
        for ($i = 0; $i < 80; $i++) {
            $acc = sprintf('acc_%03d', $i);
            $coordinator->signal($acc, 1000 + $i);
            if ($i >= 2) {
                $redis->zAdd($keys->inflightKey(0), $nowMs + 20_000, $acc);
            }
        }

        // Claim #1 claims acc_000 (1st entry in 64-entry page). Cursor must advance to 0 (not 64),
        // so acc_001 is claimed next rather than skipped!
        $first = $coordinator->claimNext(0, $nowMs);
        $this->assertNotNull($first);
        $this->assertSame('acc_000', $first->accountId);
        $this->assertSame(1, $redis->lastClaimVisitedCount);

        $second = $coordinator->claimNext(0, $nowMs);
        $this->assertNotNull($second);
        $this->assertSame('acc_001', $second->accountId);
        $this->assertSame(1, $redis->lastClaimVisitedCount);

        // Now all 78 remaining dirty accounts are inflight. Put acc_080 ready at index 0 after wrapping:
        // Set cursor mid-list (offset 40) with all 78 blocked -> must stop after 1 wrap (78 visited, not 512).
        $redis->strings[$keys->claimCursorKey(0)] = '40';
        $none = $coordinator->claimNext(0, $nowMs);
        $this->assertNull($none);
        $this->assertSame(78, $redis->lastClaimVisitedCount);
    }
}
