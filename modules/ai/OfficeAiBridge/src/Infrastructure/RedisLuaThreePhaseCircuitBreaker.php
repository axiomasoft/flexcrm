<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge\Infrastructure;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Stateless Redis Lua 3-phase circuit breaker (`closed` -> `open` -> `half_open`)
 * with zero in-memory PHP state across FPM/Octane/worker processes (`CF-13`, `ADR-N29`).
 */
final readonly class RedisLuaThreePhaseCircuitBreaker
{
    public const string STATE_CLOSED = 'closed';
    public const string STATE_OPEN = 'open';
    public const string STATE_HALF_OPEN = 'half_open';

    public const string LUA_ALLOW_SCRIPT = <<<'LUA'
        local state = redis.call('HGET', KEYS[1], 'state') or 'closed'
        local openedAt = tonumber(redis.call('HGET', KEYS[1], 'opened_at') or '0')
        local now = tonumber(ARGV[1])
        local cooldown = tonumber(ARGV[2])
        local maxProbes = tonumber(ARGV[3])
        if state == 'open' then
            if (now - openedAt) >= cooldown then
                redis.call('HSET', KEYS[1], 'state', 'half_open', 'probes', '1')
                return 'half_open'
            end
            return 'open'
        end
        if state == 'half_open' then
            local probes = tonumber(redis.call('HGET', KEYS[1], 'probes') or '0')
            if probes >= maxProbes then
                return 'open'
            end
            redis.call('HINCRBY', KEYS[1], 'probes', 1)
            return 'half_open'
        end
        return 'closed'
        LUA;

    public const string LUA_SUCCESS_SCRIPT = <<<'LUA'
        redis.call('HSET', KEYS[1], 'state', 'closed', 'failures', '0', 'probes', '0', 'opened_at', '0')
        redis.call('EXPIRE', KEYS[1], tonumber(ARGV[1]))
        return 'closed'
        LUA;

    public const string LUA_FAILURE_SCRIPT = <<<'LUA'
        local state = redis.call('HGET', KEYS[1], 'state') or 'closed'
        local now = tonumber(ARGV[1])
        local threshold = tonumber(ARGV[2])
        local ttl = tonumber(ARGV[3])
        if state == 'half_open' then
            redis.call('HSET', KEYS[1], 'state', 'open', 'opened_at', tostring(now), 'probes', '0')
            redis.call('EXPIRE', KEYS[1], ttl)
            return 'open'
        end
        local failures = tonumber(redis.call('HINCRBY', KEYS[1], 'failures', 1))
        if failures >= threshold then
            redis.call('HSET', KEYS[1], 'state', 'open', 'opened_at', tostring(now), 'probes', '0')
            redis.call('EXPIRE', KEYS[1], ttl)
            return 'open'
        end
        redis.call('HSET', KEYS[1], 'state', 'closed')
        redis.call('EXPIRE', KEYS[1], ttl)
        return 'closed'
        LUA;

    public const string LUA_STATE_SCRIPT = <<<'LUA'
        return redis.call('HGET', KEYS[1], 'state') or 'closed'
        LUA;

    /**
     * @param Closure(string, list<string>, list<string>): mixed $luaEvaluator
     *        Executes `(string $script, list<string> $keys, list<string> $args)` atomically in Redis.
     * @param Closure(): int $clockSeconds
     */
    public function __construct(
        private Closure $luaEvaluator,
        private Closure $clockSeconds,
        private int $failureThreshold = 5,
        private int $cooldownSeconds = 30,
        private int $halfOpenMaxProbes = 1,
        private int $keyTtlSeconds = 3600,
    ) {
        if ($failureThreshold < 1 || $cooldownSeconds < 1 || $halfOpenMaxProbes < 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'office_ai.invalid_circuit_config',
                detail: 'Circuit breaker thresholds and cooldown must be >= 1.',
                httpStatusOverride: 422,
            );
        }
    }

    /**
     * Checks circuit state and admits or blocks a Reverb/stream publish attempt.
     */
    #[\NoDiscard]
    public function allowRequest(string $circuitKey): string
    {
        $now = ($this->clockSeconds)();
        $state = (string) ($this->luaEvaluator)(
            self::LUA_ALLOW_SCRIPT,
            [$this->redisKey($circuitKey)],
            [(string) $now, (string) $this->cooldownSeconds, (string) $this->halfOpenMaxProbes],
        );

        if ($state === self::STATE_OPEN) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'office_ai.reverb_circuit_open',
                detail: sprintf('Redis Lua circuit breaker is OPEN for "%s".', $circuitKey),
                retryable: true,
                httpStatusOverride: 503,
                retryAfterSeconds: $this->cooldownSeconds,
            );
        }

        return $state;
    }

    #[\NoDiscard]
    public function recordSuccess(string $circuitKey): string
    {
        return (string) ($this->luaEvaluator)(
            self::LUA_SUCCESS_SCRIPT,
            [$this->redisKey($circuitKey)],
            [(string) $this->keyTtlSeconds],
        );
    }

    #[\NoDiscard]
    public function recordFailure(string $circuitKey): string
    {
        $now = ($this->clockSeconds)();

        return (string) ($this->luaEvaluator)(
            self::LUA_FAILURE_SCRIPT,
            [$this->redisKey($circuitKey)],
            [(string) $now, (string) $this->failureThreshold, (string) $this->keyTtlSeconds],
        );
    }

    #[\NoDiscard]
    public function state(string $circuitKey): string
    {
        return (string) ($this->luaEvaluator)(
            self::LUA_STATE_SCRIPT,
            [$this->redisKey($circuitKey)],
            [],
        );
    }

    private function redisKey(string $circuitKey): string
    {
        return 'ai:office:cb:'.hash('sha256', $circuitKey);
    }
}
