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
    redis.call('HDEL', KEYS[4], member)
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

-- claim_next_v2: paginated ZRANGE scan prevents head-of-line starvation beyond 64 inflight/quarantined accounts
local claim = false
local offset = 0
local pageSize = 64
local maxScan = 512
while offset < maxScan and not claim do
    local page = redis.call('ZRANGE', KEYS[1], offset, offset + pageSize - 1, 'WITHSCORES')
    if #page == 0 then
        break
    end
    for i = 1, #page, 2 do
        local member = page[i]
        local dirtyScore = page[i + 1]
        local lease = redis.call('ZSCORE', KEYS[2], member)
        local quarantine = redis.call('ZSCORE', KEYS[3], member)
        if not (lease and tonumber(lease) > nowMs) and not (quarantine and tonumber(quarantine) > nowMs) then
            local expiresAt = nowMs + inflightTtlMs
            redis.call('ZREM', KEYS[1], member)
            redis.call('ZREM', KEYS[3], member)
            redis.call('ZADD', KEYS[2], expiresAt, member)
            redis.call('HSET', KEYS[4], member, ARGV[4])
            claim = {member, tostring(dirtyScore), tostring(expiresAt)}
            break
        end
    end
    if #page < pageSize * 2 then
        break
    end
    offset = offset + pageSize
end
return claim
LUA;

    private const string SETTLE_LUA_SCRIPT = <<<'LUA'
local member = ARGV[1]
local nowMs = tonumber(ARGV[2])
local lease = redis.call('ZSCORE', KEYS[2], member)
if not lease or tonumber(lease) <= nowMs or redis.call('HGET', KEYS[3], member) ~= ARGV[3] then
    return false
end

local nextScore = 0
if ARGV[4] then
    local tail = redis.call('ZRANGE', KEYS[1], -1, -1, 'WITHSCORES')
    nextScore = math.max(nowMs + tonumber(ARGV[4]), (tonumber(tail[2]) or 0) + 1)
    redis.call('ZADD', KEYS[1], nextScore, member)
end

redis.call('ZREM', KEYS[2], member)
redis.call('HDEL', KEYS[3], member)
redis.call('HDEL', KEYS[4], member)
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

    public function inflightOwnersKey(int $shard): string
    {
        return sprintf('%s:inflight:owners:{%d}', $this->keyPrefix, $shard);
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
        $token = bin2hex(random_bytes(16));
        $res = $this->redis->evalLua(
            self::CLAIM_LUA_SCRIPT,
            [$this->dirtyKey($shard), $this->inflightKey($shard), $this->quarantineKey($shard), $this->inflightOwnersKey($shard)],
            [$now, $this->inflightTtlMs, max(1, $maxPromote), $token],
        );

        if (! is_array($res) || count($res) < 3) {
            return null;
        }

        return new DirtySetClaim(
            shard: $shard,
            accountId: (string) $res[0],
            dirtyScoreMs: (int) $res[1],
            inflightExpiresAtMs: (int) $res[2],
            token: $token,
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

    public function complete(DirtySetClaim $claim, ?int $nowMs = null): bool
    {
        return $this->settle($claim, $nowMs) !== null;
    }

    public function requeueTail(DirtySetClaim $claim, int $tailDelayMs = self::DEFAULT_TAIL_DELAY_MS, ?int $nowMs = null): ?int
    {
        return $this->settle($claim, $nowMs, max(0, $tailDelayMs));
    }

    private function settle(DirtySetClaim $claim, ?int $nowMs, ?int $tailDelayMs = null): ?int
    {
        $shard = $claim->shard;
        $args = [$claim->accountId, $nowMs ?? $this->currentMs(), $claim->token];
        if ($tailDelayMs !== null) {
            $args[] = $tailDelayMs;
        }

        $res = $this->redis->evalLua(
            self::SETTLE_LUA_SCRIPT,
            [
                $this->dirtyKey($shard),
                $this->inflightKey($shard),
                $this->inflightOwnersKey($shard),
                sprintf('%s:quarantine:failures:{%d}', $this->keyPrefix, $shard),
            ],
            $args,
        );

        return is_numeric($res) ? (int) $res : null;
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
