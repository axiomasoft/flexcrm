<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\DirtySet;

use Closure;
use FlexChassis\Outbox\Consumer\EqualJitterBackoff;
use InvalidArgumentException;

/**
 * Quarantines broken/poisoned tenant accounts into `outbox:quarantine:{shard}` with Equal Jitter
 * exponential backoff up to 300 seconds and pairs with EX_TEMPFAIL exit(75) worker respawn.
 */
final readonly class TenantQuarantinePolicy
{
    public const int EXIT_TEMPFAIL = 75;

    public const int DEFAULT_BASE_MS = 5_000;

    public const int MAX_QUARANTINE_MS = 300_000;

    /**
     * @param  (Closure(): int)|null  $nowMs
     * @param  (Closure(int, int): int)|null  $randomInt
     */
    public function __construct(
        private DirtySetRedisInterface $redis,
        private int $shardCount = 16,
        private string $keyPrefix = 'outbox',
        private int $baseMs = self::DEFAULT_BASE_MS,
        private int $capMs = self::MAX_QUARANTINE_MS,
        private ?Closure $nowMs = null,
        private ?Closure $randomInt = null,
    ) {
        if ($this->shardCount < 1 || $this->keyPrefix === '' || $this->baseMs < 1 || $this->capMs < $this->baseMs) {
            throw new InvalidArgumentException('Invalid TenantQuarantinePolicy configuration.');
        }
    }

    public function shardFor(string $accountId): int
    {
        $unsigned = (int) sprintf('%u', crc32($accountId));

        return $unsigned % $this->shardCount;
    }

    public function quarantineKey(int $shard): string
    {
        return sprintf('%s:quarantine:{%d}', $this->keyPrefix, $shard);
    }

    public function failureHashKey(int $shard): string
    {
        return sprintf('%s:quarantine:failures:{%d}', $this->keyPrefix, $shard);
    }

    public function dirtyKey(int $shard): string
    {
        return sprintf('%s:dirty:{%d}', $this->keyPrefix, $shard);
    }

    public function inflightKey(int $shard): string
    {
        return sprintf('%s:inflight:{%d}', $this->keyPrefix, $shard);
    }

    public function delayMs(int $failureCount): int
    {
        return EqualJitterBackoff::delayMs($failureCount, $this->baseMs, $this->capMs, $this->randomInt);
    }

    /**
     * Moves $accountId out of dirty/inflight into quarantine ZSET scored by `releaseAtMs`.
     */
    public function quarantine(string $accountId, string $reason = 'tenant_failure', ?int $nowMs = null): int
    {
        $shard = $this->shardFor($accountId);
        $now = $nowMs ?? $this->currentMs();
        $failures = $this->redis->hIncrBy($this->failureHashKey($shard), $accountId, 1);
        $delayMs = $this->delayMs($failures);
        $releaseAtMs = $now + $delayMs;

        $this->redis->zRem($this->dirtyKey($shard), $accountId);
        $this->redis->zRem($this->inflightKey($shard), $accountId);
        $this->redis->zAdd($this->quarantineKey($shard), $releaseAtMs, $accountId);

        return $releaseAtMs;
    }

    public function clear(string $accountId): void
    {
        $shard = $this->shardFor($accountId);
        $this->redis->zRem($this->quarantineKey($shard), $accountId);
        $this->redis->hDel($this->failureHashKey($shard), $accountId);
    }

    public function isQuarantined(string $accountId, ?int $nowMs = null): bool
    {
        $shard = $this->shardFor($accountId);
        $score = $this->redis->zScore($this->quarantineKey($shard), $accountId);
        if ($score === null) {
            return false;
        }

        return $score > ($nowMs ?? $this->currentMs());
    }

    public function quarantineUntilMs(string $accountId): ?int
    {
        $shard = $this->shardFor($accountId);

        return $this->redis->zScore($this->quarantineKey($shard), $accountId);
    }

    private function currentMs(): int
    {
        if ($this->nowMs !== null) {
            return ($this->nowMs)();
        }

        return (int) floor(microtime(true) * 1000);
    }
}
