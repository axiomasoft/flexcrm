<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\DirtySet;

use Closure;
use FlexChassis\Outbox\Contracts\DirtySetSignalInterface;
use InvalidArgumentException;

/**
 * Sharded Redis 7 Dirty-Set ZSET coordinator using:
 * - ZADD NX (`outbox:dirty:{shard}` scored by occurred_at_ms, never shifting existing scores).
 * - Atomic Lua ZMPOP claim moving accounts into a 30 s inflight lease ZSET.
 * - Expired inflight lease & expired quarantine promotion inside Lua claim.
 * - Fair tail requeue (`max(now + tailDelay, maxDirtyScore + 1)`) for noisy tenants.
 */
final readonly class RedisDirtySetCoordinator implements DirtySetSignalInterface
{
    public const int DEFAULT_SHARD_COUNT = 16;

    public const int DEFAULT_INFLIGHT_TTL_MS = 30_000;

    public const int DEFAULT_TAIL_DELAY_MS = 50;

    private const string CLAIM_LUA_SCRIPT = <<<'LUA'
local nowMs = tonumber(ARGV[1])
local inflightTtlMs = tonumber(ARGV[2])
local maxPromote = tonumber(ARGV[3])

local expiredInflight = redis.call('ZRANGEBYSCORE', KEYS[2], '-inf', nowMs, 'LIMIT', 0, maxPromote)
for _, member in ipairs(expiredInflight) do
    redis.call('ZREM', KEYS[2], member)
    local qScore = redis.call('ZSCORE', KEYS[3], member)
    if not qScore or tonumber(qScore) <= nowMs then
        if qScore then
            redis.call('ZREM', KEYS[3], member)
        end
        redis.call('ZADD', KEYS[1], 'NX', nowMs, member)
    end
end

local releasedQuarantine = redis.call('ZRANGEBYSCORE', KEYS[3], '-inf', nowMs, 'LIMIT', 0, maxPromote)
for _, member in ipairs(releasedQuarantine) do
    redis.call('ZREM', KEYS[3], member)
    redis.call('ZADD', KEYS[1], 'NX', nowMs, member)
end

for _ = 1, 64 do
    local popped = redis.call('ZMPOP', 1, KEYS[1], 'MIN', 'COUNT', 1)
    if not popped then
        return false
    end
    local entry = popped[2][1]
    local member = entry[1]
    local dirtyScore = entry[2]
    local qScore = redis.call('ZSCORE', KEYS[3], member)
    if qScore and tonumber(qScore) > nowMs then
        -- Keep account quarantined until quarantine score expires.
    else
        if qScore then
            redis.call('ZREM', KEYS[3], member)
        end
        local expiresAt = nowMs + inflightTtlMs
        redis.call('ZADD', KEYS[2], expiresAt, member)
        return {member, tostring(dirtyScore), tostring(expiresAt)}
    end
end

return false
LUA;

    private const string REQUEUE_TAIL_LUA_SCRIPT = <<<'LUA'
local member = ARGV[1]
local nowMs = tonumber(ARGV[2])
local tailDelayMs = tonumber(ARGV[3])

redis.call('ZREM', KEYS[2], member)
local tail = redis.call('ZRANGE', KEYS[1], -1, -1, 'WITHSCORES')
local maxScore = 0
if tail and tail[2] then
    maxScore = tonumber(tail[2]) or 0
end
local nextScore = math.max(nowMs + tailDelayMs, maxScore + 1)
redis.call('ZADD', KEYS[1], nextScore, member)
return tostring(nextScore)
LUA;

    /**
     * @param  (Closure(): int)|null  $nowMs
     */
    public function __construct(
        private DirtySetRedisInterface $redis,
        private int $shardCount = self::DEFAULT_SHARD_COUNT,
        private string $keyPrefix = 'outbox',
        private int $inflightTtlMs = self::DEFAULT_INFLIGHT_TTL_MS,
        private ?Closure $nowMs = null,
    ) {
        if ($this->shardCount < 1 || $this->keyPrefix === '' || $this->inflightTtlMs < 1) {
            throw new InvalidArgumentException('Invalid RedisDirtySetCoordinator configuration.');
        }
    }

    public function shardCount(): int
    {
        return $this->shardCount;
    }

    public function shardFor(string $accountId): int
    {
        $unsigned = (int) sprintf('%u', crc32($accountId));

        return $unsigned % $this->shardCount;
    }

    public function dirtyKey(int $shard): string
    {
        return sprintf('%s:dirty:{%d}', $this->keyPrefix, $shard);
    }

    public function inflightKey(int $shard): string
    {
        return sprintf('%s:inflight:{%d}', $this->keyPrefix, $shard);
    }

    public function quarantineKey(int $shard): string
    {
        return sprintf('%s:quarantine:{%d}', $this->keyPrefix, $shard);
    }

    public function signal(string $accountId, int $occurredAtMs, int $budgetMs = 50): bool
    {
        if ($accountId === '') {
            throw new InvalidArgumentException('Account identifier cannot be empty.');
        }

        $shard = $this->shardFor($accountId);

        return $this->redis->zAddNx($this->dirtyKey($shard), $occurredAtMs, $accountId, $budgetMs);
    }

    public function claimNext(int $shard, ?int $nowMs = null, int $maxPromote = 64): ?DirtySetClaim
    {
        if ($shard < 0 || $shard >= $this->shardCount) {
            throw new InvalidArgumentException(sprintf('Shard index %d out of range [0, %d].', $shard, $this->shardCount - 1));
        }

        $now = $nowMs ?? $this->currentMs();
        $res = $this->redis->evalLua(
            self::CLAIM_LUA_SCRIPT,
            [$this->dirtyKey($shard), $this->inflightKey($shard), $this->quarantineKey($shard)],
            [$now, $this->inflightTtlMs, max(1, $maxPromote)],
        );

        if (! is_array($res) || count($res) < 3) {
            return null;
        }

        return new DirtySetClaim(
            shard: $shard,
            accountId: (string) $res[0],
            dirtyScoreMs: (int) $res[1],
            inflightExpiresAtMs: (int) $res[2],
        );
    }

    public function claimAcrossShards(int $startShard = 0, ?int $nowMs = null): ?DirtySetClaim
    {
        $now = $nowMs ?? $this->currentMs();
        $start = (($startShard % $this->shardCount) + $this->shardCount) % $this->shardCount;

        for ($offset = 0; $offset < $this->shardCount; $offset++) {
            $shard = ($start + $offset) % $this->shardCount;
            $claim = $this->claimNext($shard, $now);
            if ($claim !== null) {
                return $claim;
            }
        }

        return null;
    }

    public function complete(string $accountId): void
    {
        $shard = $this->shardFor($accountId);
        $this->redis->zRem($this->inflightKey($shard), $accountId);
    }

    public function requeueTail(string $accountId, int $tailDelayMs = self::DEFAULT_TAIL_DELAY_MS, ?int $nowMs = null): int
    {
        $shard = $this->shardFor($accountId);
        $now = $nowMs ?? $this->currentMs();

        $res = $this->redis->evalLua(
            self::REQUEUE_TAIL_LUA_SCRIPT,
            [$this->dirtyKey($shard), $this->inflightKey($shard)],
            [$accountId, $now, max(0, $tailDelayMs)],
        );

        return (int) $res;
    }

    public function dirtyScore(string $accountId): ?int
    {
        return $this->redis->zScore($this->dirtyKey($this->shardFor($accountId)), $accountId);
    }

    public function inflightScore(string $accountId): ?int
    {
        return $this->redis->zScore($this->inflightKey($this->shardFor($accountId)), $accountId);
    }

    private function currentMs(): int
    {
        if ($this->nowMs !== null) {
            return ($this->nowMs)();
        }

        return (int) floor(microtime(true) * 1000);
    }
}
