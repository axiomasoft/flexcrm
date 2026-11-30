<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\DirtySet;

use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Fault-isolated tenant outbox worker loop enforcing:
 * - Strict fairness slice budgets: MAX_BATCH = 50, MAX_SLICE_MS = 1500 (tail requeued to back).
 * - Immediate tenant quarantine (Equal Jitter up to 300 s) + exit(75) EX_TEMPFAIL respawn on
 *   DB failure, open-TX leak, or RuntimePoisonedException.
 */
final class FaultIsolatedWorkerLoop
{
    public const int MAX_BATCH = 50;

    public const int MAX_SLICE_MS = 1500;

    public const int EX_TEMPFAIL = TenantQuarantinePolicy::EXIT_TEMPFAIL;

    private int $nextShardCursor = 0;

    /** @var Closure(int): void */
    private readonly Closure $exitHandler;

    /**
     * @param  (Closure(int): void)|null  $exitHandler
     */
    public function __construct(
        private readonly RedisDirtySetCoordinator $coordinator,
        private readonly TenantQuarantinePolicy $quarantine,
        private readonly int $maxBatch = self::MAX_BATCH,
        private readonly int $maxSliceMs = self::MAX_SLICE_MS,
        private readonly int $tailDelayMs = RedisDirtySetCoordinator::DEFAULT_TAIL_DELAY_MS,
        ?Closure $exitHandler = null,
    ) {
        if ($this->maxBatch < 1 || $this->maxSliceMs < 1 || $this->tailDelayMs < 0) {
            throw new InvalidArgumentException('FaultIsolatedWorkerLoop budgets must be positive.');
        }

        $this->exitHandler = $exitHandler ?? static function (int $code): never {
            exit($code);
        };
    }

    /**
     * Executes one fair tenant slice.
     *
     * @param  Closure(string, int, int): TenantSliceResult  $processAccount
     */
    public function runOnce(Closure $processAccount, ?int $nowMs = null): WorkerStepResult
    {
        $claim = $this->coordinator->claimAcrossShards($this->nextShardCursor, $nowMs);
        if ($claim === null) {
            return WorkerStepResult::idle();
        }

        $this->nextShardCursor = ($claim->shard + 1) % $this->coordinator->shardCount();

        try {
            $slice = $processAccount($claim->accountId, $this->maxBatch, $this->maxSliceMs);
            if ($slice->openTransactionLeak) {
                throw new RuntimePoisonedException(sprintf(
                    'Tenant "%s" leaked an open database transaction across worker slice exit.',
                    $claim->accountId,
                ));
            }
        } catch (Throwable $e) {
            $this->quarantine->quarantine($claim->accountId, $e->getMessage(), $nowMs);
            ($this->exitHandler)(self::EX_TEMPFAIL);

            return WorkerStepResult::quarantined($claim->accountId, self::EX_TEMPFAIL);
        }

        $this->quarantine->clear($claim->accountId);

        if ($slice->hasMoreWork || $slice->processedCount >= $this->maxBatch) {
            $this->coordinator->requeueTail($claim->accountId, $this->tailDelayMs, $nowMs);

            return WorkerStepResult::processed($claim->accountId, $slice->processedCount, true);
        }

        $this->coordinator->complete($claim->accountId);

        return WorkerStepResult::processed($claim->accountId, $slice->processedCount, false);
    }

    /**
     * Executes up to $maxSlices slices, stopping on idle or quarantine exit.
     *
     * @param  Closure(string, int, int): TenantSliceResult  $processAccount
     * @return list<WorkerStepResult>
     */
    public function runSlices(Closure $processAccount, int $maxSlices, ?int $nowMs = null): array
    {
        $results = [];
        for ($i = 0; $i < $maxSlices; $i++) {
            $step = $this->runOnce($processAccount, $nowMs);
            $results[] = $step;
            if ($step->idle || $step->quarantined) {
                break;
            }
        }

        return $results;
    }
}
