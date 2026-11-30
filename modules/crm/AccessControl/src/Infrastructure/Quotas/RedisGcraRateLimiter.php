<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Quotas;

use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use Illuminate\Database\DatabaseManager;
use Illuminate\Redis\Connections\Connection;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final readonly class RedisGcraRateLimiter
{
    private const string SCRIPT = <<<'LUA'
        local interval = tonumber(ARGV[1])
        local burst = tonumber(ARGV[2])
        local time = redis.call('TIME')
        local now = tonumber(time[1]) * 1000000 + tonumber(time[2])
        local stored = redis.call('GET', KEYS[1])
        local tat = stored and tonumber(stored) or now
        local next_tat = math.max(now, tat) + interval
        local wait = next_tat - now - interval * burst
        if wait > 0 then
            return math.ceil(wait / 1000000)
        end
        local ttl = math.ceil((next_tat - now) / 1000)
        redis.call('SET', KEYS[1], string.format('%.0f', next_tat), 'PX', ttl)
        return 0
        LUA;

    public function __construct(private Connection $redis, private DatabaseManager $databases) {}

    public function consume(string $account, string $bucket, int $intervalMicros, int $burst): void
    {
        if (preg_match(WireContext::UUID_V7, $account) !== 1 || $bucket === '' || strlen($bucket) > 256
            || $intervalMicros < 1 || $intervalMicros > 86_400_000_000 || $burst < 1
            || $burst > intdiv(86_400_000_000, $intervalMicros)) {
            throw new InvalidArgumentException('Invalid GCRA bucket or rate.');
        }
        foreach ($this->databases->getConnections() as $db) {
            if ($db->transactionLevel() !== 0) {
                throw new LogicException('Redis rate limiting requires Tx0.');
            }
        }

        try {
            $key = 't:'.$account.':rate:gcra:v1:'.hash('sha256', $bucket);
            $retry = $this->redis->eval(self::SCRIPT, 1, $key, $intervalMicros, $burst);
        } catch (RuntimeException|\RedisException|\Predis\Connection\ConnectionException) {
            throw self::unavailable();
        }
        if (!is_int($retry) || $retry < 0 || $retry > 86_400) {
            throw self::unavailable();
        }
        if ($retry > 0) {
            throw new WireError('rate_limit_exceeded', 429, 'The request rate exceeds the permitted rate.', true, $retry);
        }
    }

    private static function unavailable(): WireError
    {
        return new WireError('rate_limiter_unavailable', 503, 'The request rate could not be verified.', true);
    }
}
